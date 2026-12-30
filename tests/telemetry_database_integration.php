<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Telemetry\TelemetryClientInterface;
use HScript\Telemetry\TelemetryReporter;
use HScript\Update\VersionedMigration;

if (getenv('H_SCRIPT_TELEMETRY_DB_TEST') !== '1')
{
	echo "Telemetry database integration test skipped.\n";
	return;
}

$databaseName = (string)(getenv('H_SCRIPT_TELEMETRY_DB_NAME') ?: '');
if ($databaseName !== 'fixture' || getenv('DB_NAME') !== $databaseName)
	throw new RuntimeException('Isolated telemetry test database name is required');

$root = dirname(__DIR__);
$domain = (string)(getenv('APP_DOMAIN') ?: 'hs.local');
$_SERVER += array(
	'SERVER_NAME' => $domain,
	'HTTP_HOST' => $domain,
	'SCRIPT_NAME' => '/tests/telemetry_database_integration.php',
	'SERVER_PORT' => 80,
	'REQUEST_URI' => '/',
	'SERVER_ADDR' => '127.0.0.1',
	'REMOTE_ADDR' => '127.0.0.1',
);
chdir($root);
require $root . '/vendor/autoload.php';
global $_cfg;
$_cfg = array();
require $root . '/_config.php';
$_cfg['db_name'] = $databaseName;
require $root . '/module/dbinit.php';

$assert = static function (bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
};
if (getenv('H_SCRIPT_TELEMETRY_EMPTY_BASE') !== '1')
{
	$statements = preg_split('/;\s*(?:\r?\n|$)/', (string)file_get_contents($root . '/migrations/20260725_add_installation_telemetry.sql'));
	foreach (is_array($statements) ? $statements : array() as $statement)
		if (trim($statement) !== '')
			$db->query($statement);
}

$migration = VersionedMigration::fromFile($root . '/migrations/versioned/202609101200_telemetry_ingestion.php');
$migration->apply($db);
$migration->apply($db);
$proofMigration = VersionedMigration::fromFile($root . '/migrations/versioned/202609221200_domain_proof.php');
$proofMigration->apply($db);
$proofMigration->apply($db);

// Existing migration files remain verifiable on clean installs and upgrades.
foreach (array('Installations', 'InstallationReports', 'TelemetryServiceTokens', 'InstallationIpHistory', 'InstallationDomainEvents', 'TelemetryIngestionCounters') as $table)
	$assert((int)$db->fetch1($db->query(
		'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
		array($table)
	)) === 1, 'Telemetry migration did not create ' . $table);
foreach (array('TIVERSIONLIST', 'TIREPORTSTATE', 'TISTATSCONSENT', 'TIIPLIST') as $index)
	$assert((int)$db->fetch1($db->query(
		'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'Installations\' AND INDEX_NAME=?',
		array($index)
	)) > 0, 'Telemetry migration did not create list index ' . $index);

// Only the I/O boundary is simulated. Use the real SQL gate and persist the
// installation between requests. No local collector tables are used at runtime.
require $root . '/_dbstru.php';
$db->query('CREATE TEMPORARY TABLE Cfg (' . $_dbstru['Cfg'] . ') ENGINE=InnoDB');
$client = new class implements TelemetryClientInterface {
	public array $calls = array();
	public bool $expired = true;
	public function request(string $method, string $path, array $payload, string $token): array
	{
		$this->calls[] = compact('method', 'path', 'payload', 'token');
		if ($path === 'report' && $this->expired)
		{
			$this->expired = false;
			return array('ok' => false, 'status' => 401, 'error' => 'registration_required');
		}
		$data = $path === 'domain-verification'
			? array('state' => 'verified', 'verified_until' => time() + 172800)
			: array('public_metrics' => array('processed' => '123.12345678', 'platforms' => 9, 'updated_at' => time()));
		return array('ok' => true, 'status' => 200, 'data' => $data);
	}
};
$readConfig = static function () use ($db): array {
	$config = array();
	foreach ($db->fetchRows($db->query("SELECT Prop, Val FROM Cfg WHERE Module='Telemetry'")) as $row)
		$config['Telemetry_' . $row['Prop']] = $row['Val'];
	return $config;
};
$reporter = new TelemetryReporter($db, array(), 'client.example.org', $client);
$assert($reporter->register()['ok'], 'Registration failed');
$registered = $readConfig();
$assert((int)$registered['Telemetry_Registered'] === 1 && $registered['Telemetry_Domain'] === 'client.example.org',
	'Registration was not persisted');
$assert($reporter->report()['error'] === 'telemetry_cooldown' && $reporter->report(null, true)['error'] === 'telemetry_cooldown',
	'Manual/cron gate did not suppress immediate retries');
$assert(count($client->calls) === 2, 'Cooldown caused network traffic');

$db->query("UPDATE Cfg SET Val='0' WHERE Module='Telemetry' AND Prop='NetworkAttemptAt'");
$reporter = new TelemetryReporter($db, $readConfig(), 'client.example.org', $client);
$assert($reporter->report(null, true)['ok'], 'Client did not recover after collector registration expired');
$assert(array_column($client->calls, 'path') === array('register', 'domain-verification', 'report', 'register', 'report'),
	'Unexpected re-registration sequence');
$assert($client->calls[2] === $client->calls[4], 'Retry changed immutable daily report');
foreach ($client->calls as $call)
{
	$assert($call['payload']['installation_id'] === $registered['Telemetry_InstallationID']
		&& $call['token'] === $registered['Telemetry_Token'], 'Re-registration replaced a persisted identity');
	$assert(!isset($call['payload']['public_stats']), 'Published statistics without consent');
}
$current = $readConfig();
$assert(json_decode($current['Telemetry_PublicMetrics'], true)['platforms'] === 9, 'Missing public homepage count');
$assert((int)$current['Telemetry_Registered'] === 1 && (int)$current['Telemetry_NextAttemptAt'] > time(),
	'Did not persist successful retry');
echo "Telemetry client database tests passed.\n";
