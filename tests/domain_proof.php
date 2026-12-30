<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Database\Connection;
use HScript\Telemetry\DomainProofDocument;
use HScript\Telemetry\TelemetryAttemptGate;
use HScript\Telemetry\TelemetryClientInterface;
use HScript\Telemetry\TelemetryReporter;

require dirname(__DIR__) . '/vendor/autoload.php';
$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
	$checks++;
	if (!$ok) throw new RuntimeException($message);
};

$now = time();
$config = array('Telemetry_InstallationID' => '123e4567-e89b-42d3-a456-426614174099', 'Telemetry_Domain' => 'example.org');
$proof = array('installation_id' => $config['Telemetry_InstallationID'], 'domain' => 'example.org', 'nonce' => str_repeat('f', 64), 'expires_at' => $now + 600);
$config['Telemetry_DomainProof'] = json_encode($proof + array('secret' => 'must-not-leak'));
$assert(DomainProofDocument::fromConfig($config, $now) === $proof, 'Stored proof not served or extra fields leaked');
$assert(DomainProofDocument::fromConfig($config, $now + 600) === null, 'Expired document served');
$assert(DomainProofDocument::fromConfig($config, $now - 30) === $proof, 'Small clock skew broke proof publication');
$assert(DomainProofDocument::fromConfig($config, $now - 61) === null, 'Overlong expiry accepted');
$config['Telemetry_Domain'] = 'other.org';
$assert(DomainProofDocument::fromConfig($config, $now) === null, 'Proof survived domain change');

$db = new class extends Connection {
	public array $config = array();
	public function replace($table, $values, $fields = '') {
		$this->config[$values['Module'] . '_' . $values['Prop']] = $values['Val'];
		return true;
	}
};
$client = new class($db, $assert) implements TelemetryClientInterface {
	public int $proofCalls = 0;
	public bool $fail = false;
	public function __construct(private $db, private $assert) {}
	public function request(string $method, string $path, array $payload, string $token): array {
		$data = array();
		if ($path === 'domain-verification') {
			$this->proofCalls++;
			if ($this->fail) throw new RuntimeException('Synthetic outage');
			if ($payload['operation'] === 'challenge') $data = array('state' => 'challenge', 'nonce' => str_repeat('e', 64), 'expires_at' => time() + 630);
			else {
				$document = DomainProofDocument::fromConfig($this->db->config);
				($this->assert)($document !== null && $document['installation_id'] === $payload['installation_id'] && $document['domain'] === $payload['domain'], 'Reporter did not publish challenge before verification');
				$data = array('state' => 'verified', 'verified_until' => time() + DomainProofDocument::LIFETIME + 30,
					'public_metrics' => array('processed' => 50, 'platforms' => 1, 'updated_at' => time()));
			}
		}
		return array('ok' => true, 'status' => 200, 'data' => $data);
	}
};
$gate = new class($db) extends TelemetryAttemptGate {
	public function claim(bool $manual = false): array { return ['allowed' => true, 'retry_after' => 0]; }
};
$reporter = new TelemetryReporter($db, array(), 'example.org', $client, $gate);
$assert($reporter->register()['ok'], 'Registration failed');
$assert($client->proofCalls === 2 && $db->config['Telemetry_DomainVerifiedUntil'] > time(), 'Handshake incomplete');
$assert(json_decode($db->config['Telemetry_PublicMetrics'], true)['platforms'] === 1, 'Verified eligibility not reflected in cached metrics');
$assert(DomainProofDocument::fromConfig($db->config) === null, 'Consumed challenge still published');
$reporter->report();
$assert($client->proofCalls === 2, 'Fresh proof re-requested');
$client->fail = true;
$changed = new TelemetryReporter($db, $db->config, 'changed.org', $client, $gate);
$assert($changed->register()['ok'], 'Proof outage broke registration');
$assert((int)$db->config['Telemetry_DomainVerifiedUntil'] === 0, 'Domain change preserved verification');
$assert($db->config['Telemetry_DomainProofError'] === 'proof_local_error', 'Proof failure not recorded');

// The configurator must not register, refresh an expired domain or post a
// report as a side effect of reading the operator's confirmation.
$lookup = new class implements TelemetryClientInterface {
	public array $requests = [];
	public array $result = [];
	public function request(string $method, string $path, array $payload, string $token): array
	{
		$this->requests[] = [$method, $path, $payload, $token];
		if (!$this->result) throw new RuntimeException('Offline');
		return $this->result;
	}
};
$control = [
	'telemetry_endpoint' => 'https://h-script.com/api/v1/installations',
	'Telemetry_InstallationID' => $config['Telemetry_InstallationID'],
	'Telemetry_Token' => 'hsi_' . str_repeat('e', 64),
];
$read = static fn(array $overrides = [], string $domain = 'h-script.com'): array =>
	TelemetryReporter::ownershipStatus($overrides + $control, $domain, $lookup);
$until = time() + 300;
$active = ['state' => 'active', 'until_ts' => $until];
$ok = ['ok' => true, 'status' => 200, 'data' => $active];
$lookup->result = $ok;
$assert($read() === ['active', $until], 'Active ownership not displayed');
$assert($lookup->requests === [['POST', 'domain-verification', [
	'operation' => 'ownership_status', 'domain' => 'h-script.com', 'installation_id' => $control['Telemetry_InstallationID'],
], $control['Telemetry_Token']]], 'Unexpected request or body');
$lookup->result = ['data' => ['state' => 'inactive', 'until_ts' => 0]] + $ok;
$assert($read(['telemetry_endpoint' => TelemetryReporter::DEFAULT_ENDPOINT]) === ['inactive', 0], 'Cached ownership after revocation');
foreach ([
	[], ['ok' => false] + $ok, ['status' => 401] + $ok, ['status' => 503] + $ok,
	['data' => ['until_ts' => time() - 1] + $active] + $ok,
	['data' => ['until_ts' => time() + 900000] + $active] + $ok,
	['data' => ['until_ts' => (string)$until] + $active] + $ok,
	['data' => ['state' => 'verified'] + $active] + $ok,
	['data' => ['state' => 'inactive'] + $active] + $ok,
	['data' => $active + ['unrelated' => 1]] + $ok,
] as $reply)
{
	$lookup->result = $reply;
	$assert($read() === ['unknown', 0], 'Invalid or unavailable response misreported ownership');
}
$lookup->result = $ok;
$before = count($lookup->requests);
$assert($read([], 'client.example.org') === ['unknown', 0], 'Unexpected site');
foreach ([
	['Telemetry_Token' => ''], ['Telemetry_Token' => $control['Telemetry_Token'] . "\n"],
	['Telemetry_InstallationID' => 'invalid'], ['Telemetry_InstallationID' => $control['Telemetry_InstallationID'] . "\n"],
	['telemetry_endpoint' => 'https://custom.example.org/api/v1/installations'],
	['telemetry_endpoint' => 'https://hub.h-script.com:443/api/v1/installations'],
	['telemetry_endpoint' => TelemetryReporter::DEFAULT_ENDPOINT . '/other'],
] as $change)
	$assert($read($change) === ['unknown', 0], 'Identity or endpoint validation failed');
$assert(count($lookup->requests) === $before, 'Unexpected transport call for an ineligible installation');
echo 'Domain proof tests passed (' . $checks . " checks).\n";
