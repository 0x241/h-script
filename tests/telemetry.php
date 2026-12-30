<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Application;
use HScript\Database\Connection;
use HScript\Telemetry\PublicStats;
use HScript\Telemetry\TelemetryClientInterface;
use HScript\Telemetry\TelemetryReporter;
use HScript\Telemetry\TelemetryAttemptGate;

require dirname(__DIR__) . '/vendor/autoload.php';

final class PayloadTestAttemptGate extends TelemetryAttemptGate {
    public function claim(bool $manual = false): array { return ['allowed' => true, 'retry_after' => 0]; }
}

function telemetryAssert(bool $condition, string $message): void
{
	if (!$condition)
		throw new RuntimeException($message);
}

final class TelemetryFakeClient implements TelemetryClientInterface
{
	public array $requests = array();
	public function __construct(private bool $available = true) {}
	public function request(string $method, string $path, array $payload, string $token): array
	{
		$this->requests[] = compact('method', 'path', 'payload', 'token');
		return $this->available
			? array('ok' => true, 'status' => 200, 'error' => '', 'data' => array(
				'dns_status' => 'matched', 'dns_checked_at' => time(), 'dns_error_code' => '',
			))
			: array('ok' => false, 'status' => 0, 'error' => 'network_error', 'data' => array());
	}
}

final class TelemetryFakeConnection extends Connection
{
	public array $config = array();

	public function replace($table, $fieldsAndValues, $fields = '')
	{
		telemetryAssert($table === 'Cfg' && $fieldsAndValues['Module'] === 'Telemetry', 'Unexpected telemetry write');
		$this->config['Telemetry_' . $fieldsAndValues['Prop']] = $fieldsAndValues['Val'];
		return 1;
	}
}

// Inspect the selected transport without sending a token or issuing network requests.
$endpoint = static function (array $config): string {
	$reporter = new TelemetryReporter(new TelemetryFakeConnection(), $config, 'client.example.org');
	$transport = (new ReflectionProperty($reporter, 'client'))->getValue($reporter);
	return (new ReflectionProperty($transport, 'endpoint'))->getValue($transport);
};
$previousEndpoint = getenv('TELEMETRY_ENDPOINT');
try
{
	$hub = 'https://hub.h-script.com/api/v1/installations';
	$legacy = 'https://h-script.com/api/v1/installations';
	putenv('TELEMETRY_ENDPOINT');
	telemetryAssert($endpoint(array()) === $hub, 'Default URL does not point to Hub');
	putenv('TELEMETRY_ENDPOINT=' . $legacy);
	telemetryAssert($endpoint(array()) === $hub, 'Previous Docker default did not migrate');
	putenv('TELEMETRY_ENDPOINT=https://custom.example.org/v1');
	telemetryAssert($endpoint(array()) === 'https://custom.example.org/v1', 'Environment override ignored');
	telemetryAssert($endpoint(array('telemetry_endpoint' => $legacy)) === $hub, 'Previous installer URL did not migrate');
	foreach (array('https://explicit.example.org/reporting', $legacy . '/custom', 'https://h-script.com:8443/api/v1/installations') as $url)
		telemetryAssert($endpoint(array('telemetry_endpoint' => $url)) === $url, 'Custom installation endpoint changed');
}
finally
{
	putenv($previousEndpoint === false ? 'TELEMETRY_ENDPOINT' : 'TELEMETRY_ENDPOINT=' . $previousEndpoint);
}

$expectedApplicationVersion = trim((string)file_get_contents(dirname(__DIR__) . '/VERSION'));
telemetryAssert(Application::NAME === 'H-Script', 'Application name is invalid');
telemetryAssert(Application::version() === $expectedApplicationVersion, 'Application version is invalid');

$publicStats = PublicStats::fromDepositStats(array(
	'worked' => 12,
	'users' => 25,
	'usersonline' => 3,
	'zin2' => array('USD' => 100.5, 'BTC' => 0.25),
	'zout2' => array('USD' => 40),
	'zin' => 100.5,
	'zout' => 40,
	'zref' => 2,
	'zreinv' => 7,
	'deps' => 8,
	'depsclosed' => 4,
	'lastuser' => array('uLogin' => 'must-not-leak'),
	'lastinop' => array('uLogin' => 'must-not-leak'),
), array(1 => array('cCurrID' => 'USD')));
telemetryAssert($publicStats['users_total'] === 25 && $publicStats['cash_in_by_currency']['BTC'] === '0.25000000',
	'Public totals were not preserved');
telemetryAssert(!str_contains(json_encode($publicStats, JSON_THROW_ON_ERROR), 'must-not-leak'), 'Personal details leaked');

$reporterDb = new TelemetryFakeConnection();
$reporterClient = new TelemetryFakeClient();
$reporter = new TelemetryReporter($reporterDb, array(
	'Telemetry_SharePublicStats' => 1,
	'Telemetry_Registered' => 0,
), 'reporter.example.org', $reporterClient, new PayloadTestAttemptGate($reporterDb));
telemetryAssert($reporter->register()['ok'], 'Mandatory registration failed');
$registrationRequest = $reporterClient->requests[0];
telemetryAssert($registrationRequest['path'] === 'register', 'Reporter used the wrong registration route');
telemetryAssert(!array_key_exists('ip', $registrationRequest['payload']), 'Reporter submitted a client IP');
telemetryAssert($registrationRequest['payload']['schema_version'] === 2, 'Reporter omitted contract schema version');
telemetryAssert(preg_match('/^hsi_[a-f0-9]{64}$/', $registrationRequest['token']) === 1, 'Reporter token was not generated');
telemetryAssert(isset($reporterDb->config['Telemetry_InstallationID'], $reporterDb->config['Telemetry_Token']), 'Identity was not persisted before registration');
telemetryAssert(($reporterDb->config['Telemetry_DnsStatus'] ?? '') === 'matched', 'Reporter did not persist DNS status');
$reporter->report($publicStats);
$reporter->report($publicStats);
$dailyRequests = array_values(array_filter($reporterClient->requests, static fn(array $request): bool => $request['path'] === 'report'));
$firstDailyPayload = $dailyRequests[0]['payload'];
$secondDailyPayload = $dailyRequests[1]['payload'];
telemetryAssert($firstDailyPayload === $secondDailyPayload, 'Daily retry payload is not idempotent');
telemetryAssert(isset($firstDailyPayload['domain'], $firstDailyPayload['sequence']), 'Daily report lacks domain or sequence');

// A manual retry and cron must not reuse today's public totals after withdrawal
// or when this installation has since switched to demo mode.
$cachedConfig = $reporterDb->config;
telemetryAssert(isset($firstDailyPayload['public_stats']), 'Consenting report did not include public totals');
foreach ([['Telemetry_SharePublicStats' => 0], ['Telemetry_SharePublicStats' => 1, 'demo_mode' => '1']] as $mode)
{
	$retryClient = new TelemetryFakeClient();
	$retryDb = new TelemetryFakeConnection();
	$retryDb->config = $mode + $cachedConfig;
	$retry = new TelemetryReporter($retryDb, $retryDb->config, 'reporter.example.org', $retryClient, new PayloadTestAttemptGate($retryDb));
	$outcome = $retry->report($publicStats, empty($mode['demo_mode']));
	telemetryAssert(!empty($outcome['ok']) && !empty($outcome['report_deferred']), 'Consent change did not defer cached report');
	telemetryAssert(count($retryClient->requests) === 1 && $retryClient->requests[0]['path'] === 'register'
		&& $retryClient->requests[0]['payload']['stats_consent'] === false
		&& !isset($retryClient->requests[0]['payload']['public_stats']), 'Private retry replayed public data');
	telemetryAssert($retryClient->requests[0]['payload']['installation_id'] === $registrationRequest['payload']['installation_id']
		&& $retryClient->requests[0]['token'] === $registrationRequest['token']
		&& $retryDb->config['Telemetry_ReportPayload'] === $cachedConfig['Telemetry_ReportPayload'],
		'Consent change replaced identity or rewrote the daily sequence');
}

$demoClient = new TelemetryFakeClient();
$demoReporter = new TelemetryReporter(new TelemetryFakeConnection(), array(
	'Telemetry_SharePublicStats' => 1,
	'Telemetry_Registered' => 1,
	'demo_mode' => '1',
), 'demo.example.org', $demoClient, new PayloadTestAttemptGate($reporterDb));
$demoReporter->report($publicStats);
telemetryAssert($demoClient->requests[0]['payload']['stats_consent'] === false, 'Demo aggregates were not isolated');
telemetryAssert(!isset($demoClient->requests[0]['payload']['public_stats']), 'Demo aggregates entered an external report');
$offlineDb = new TelemetryFakeConnection();
$offlineResult = (new TelemetryReporter($offlineDb, array(), 'offline.example.org', new TelemetryFakeClient(false), new PayloadTestAttemptGate($offlineDb)))->register();
telemetryAssert(!$offlineResult['ok'], 'Unavailable collector was reported as available');
telemetryAssert(isset($offlineDb->config['Telemetry_InstallationID'], $offlineDb->config['Telemetry_Token']), 'Fail-open registration did not persist identity');
telemetryAssert((int)($offlineDb->config['Telemetry_NextAttemptAt'] ?? 0) > time(), 'Fail-open registration did not schedule a retry');
$telemetryRoot = dirname(__DIR__);
$telemetryCron = (string)file_get_contents($telemetryRoot . '/module/telemetry/oncron.php');
$telemetryRoutes = (string)file_get_contents($telemetryRoot . '/module/_config.php');
$telemetryInstaller = (string)file_get_contents($telemetryRoot . '/module/_config/install.php');
$telemetrySettings = (string)file_get_contents($telemetryRoot . '/module/_config/hub.php');
telemetryAssert(!str_contains($telemetryRoutes, 'setup_telemetry') && !str_contains($telemetryRoutes, 'admin/setup/telemetry')
	&& !file_exists($telemetryRoot . '/module/system/admin/setup_telemetry.php'), 'Former admin telemetry controls remain accessible');
telemetryAssert(str_contains($telemetryRoutes, "'telemetry' => 1440") && str_contains($telemetryCron, '$telemetryReporter->report('), 'Daily cron retry is not wired');
telemetryAssert(str_contains($telemetryInstaller, "['Telemetry_Enabled'] = 1") && str_contains($telemetrySettings, "['Telemetry_Enabled'] = 1"), 'Mandatory general telemetry can be disabled');
telemetryAssert(!str_contains($telemetrySettings, 'telemetryEnabled'), 'Telemetry settings expose a general telemetry off switch');

foreach (array(
	'src/Telemetry/InstallationRepository.php', 'src/Telemetry/TelemetryServiceTokenRepository.php',
	'src/Telemetry/DomainProofService.php', 'module/system/admin/setup_collector.php',
	'tpl/system/admin/setup_collector.twig', 'tpl/account/_service_token_access.twig',
) as $path)
	telemetryAssert(!file_exists($telemetryRoot . '/' . $path), 'Server-only component packaged with the client: ' . $path);
telemetryAssert(!str_contains($telemetryRoutes, 'setup_collector'), 'Server-only settings still registered');

echo "Telemetry client component tests passed.\n";
