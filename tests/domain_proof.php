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
echo 'Domain proof tests passed (' . $checks . " checks).\n";
