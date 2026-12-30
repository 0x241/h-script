<?php

namespace HScript\Telemetry;

use HScript\Application;
use HScript\Database\Connection;
use HScript\Observability\MetricRegistry;
use Throwable;

/**
 * Maintains installation identity and submits registration and heartbeat data.
 *
 * Reporting is fail-open: collector errors are recorded for diagnostics but do
 * not interrupt the installed H-Script application.
 */
final class TelemetryReporter
{
	private const SCHEMA_VERSION = 2;
	public const DEFAULT_ENDPOINT = 'https://hub.h-script.com/api/v1/installations';
	private const LEGACY_ENDPOINT = 'https://h-script.com/api/v1/installations';

	private Connection $db;
	private array $config;
	private string $domain;
	private TelemetryClientInterface $client;
	private TelemetryAttemptGate $attemptGate;

	public function __construct(
		Connection $db,
		array $config,
		string $domain = '',
		?TelemetryClientInterface $client = null,
		?TelemetryAttemptGate $attemptGate = null
	) {
		$this->db = $db;
		$this->config = $config;
		$this->domain = self::normalizeDomain(
			$domain
				?: (string)($config['Telemetry_Domain'] ?? '')
				?: (string)(getenv('APP_DOMAIN') ?: '')
				?: (string)($_SERVER['SERVER_NAME'] ?? '')
		);
		$this->client = $client ?: new TelemetryClient(self::endpoint($config));
		$this->attemptGate = $attemptGate ?: new TelemetryAttemptGate($db);
	}

	private static function endpoint(array $config): string
	{
		$endpoint = trim((string)($config['telemetry_endpoint'] ?? ''));
		if ($endpoint === '')
			$endpoint = trim((string)(getenv('TELEMETRY_ENDPOINT') ?: self::DEFAULT_ENDPOINT));
		// Existing Docker and hosting configurations can still supply the old
		// first-party URL. Do not reroute custom hosts, ports, or paths.
		return $endpoint === self::LEGACY_ENDPOINT ? self::DEFAULT_ENDPOINT : $endpoint;
	}

	/**
	 * Read only the current indication for the configurator. Never create an
	 * identity, touch the reporting schedule, or trust an earlier confirmation.
	 * @return array{0: 'unknown'|'active'|'inactive', 1: int}
	 */
	public static function ownershipStatus(array $config, string $domain, ?TelemetryClientInterface $client = null): array
	{
		$unknown = ['unknown', 0];
		$id = $config['Telemetry_InstallationID'] ?? null;
		$token = $config['Telemetry_Token'] ?? null;
		if ($domain !== 'h-script.com' || self::endpoint($config) !== self::DEFAULT_ENDPOINT
			|| !is_string($id) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id)
			|| !is_string($token) || !preg_match('/^hsi_[a-f0-9]{64}$/D', $token))
			return $unknown;
		try
		{
			$client ??= new TelemetryClient(self::DEFAULT_ENDPOINT);
			$result = $client->request('POST', 'domain-verification', [
				'operation' => 'ownership_status', 'domain' => $domain, 'installation_id' => $id,
			], $token);
			$data = $result['data'] ?? null;
			if (($result['ok'] ?? false) !== true || ($result['status'] ?? 0) !== 200
				|| !is_array($data) || count($data) !== 2 || !is_int($data['until_ts'] ?? null))
				return $unknown;
			$until = $data['until_ts'];
			$now = time();
			if (($data['state'] ?? '') === 'active' && $until > $now
				&& $until <= $now + DomainProofDocument::LIFETIME + DomainProofDocument::CLOCK_SKEW)
				return ['active', $until];
			return ($data['state'] ?? '') === 'inactive' && $until === 0 ? ['inactive', 0] : $unknown;
		}
		catch (Throwable)
		{
			return $unknown;
		}
	}

	public function register(bool $manual = false): array
	{
		return $this->guarded(fn() => $this->registerInternal(), $manual);
	}

	public function report(?array $publicStats = null, bool $manual = false): array
	{
		return $this->guarded(fn() => $this->reportInternal($publicStats), $manual);
	}

	private function guarded(callable $attempt, bool $manual): array
	{
		try { $claim = $this->attemptGate->claim($manual); }
		catch (Throwable) {
			return ['ok' => false, 'status' => 0, 'error' => 'telemetry_attempt_unavailable', 'data' => []];
		}
		if (!$claim['allowed']) return ['ok' => false, 'status' => 429, 'error' => 'telemetry_cooldown', 'retry_after' => $claim['retry_after'], 'data' => []];
		return $attempt();
	}

	private function registerInternal(): array
	{
		try
		{
			$identity = $this->ensureIdentity();
			$result = $this->client->request('POST', 'register', array(
				'schema_version' => self::SCHEMA_VERSION,
				'installation_id' => $identity['id'],
				'domain' => $this->domain,
				'version' => Application::version(),
				'installed_at' => $identity['installed_at'],
				'stats_consent' => $this->sharesPublicStats(),
			), $identity['token']);
			$this->recordResult($result, !empty($result['ok']));
			if (!empty($result['ok'])) $this->verifyDomain($identity);
			return $result;
		}
		catch (Throwable $exception)
		{
			$result = array('ok' => false, 'status' => 0, 'error' => 'local_error', 'data' => array());
			$this->recordResult($result, false);
			if (function_exists('xAddToLog'))
				\xAddToLog('Telemetry registration failed: ' . $exception->getMessage(), 'telemetry');
			return $result;
		}
	}

	private function reportInternal(?array $publicStats = null): array
	{
		try
		{
			$identity = $this->ensureIdentity();
			$registration = null;
			if (empty($this->config['Telemetry_Registered']) || !empty($identity['domain_changed']))
			{
				$registration = $this->registerInternal();
				if (empty($registration['ok']))
					return $registration;
			}

			$payload = $this->dailyPayload($identity, $publicStats);
			if ($payload === null)
			{
				// Each UTC day has one immutable report. Communicate the current
				// preference without replaying old data or changing that sequence.
				$registration ??= $this->registerInternal();
				if (!empty($registration['ok']))
					$this->writeConfig('NextAttemptAt', (intdiv(time(), 86400) + 1) * 86400);
				return $registration + ['report_deferred' => true];
			}

			$result = $this->client->request('POST', 'report', $payload, $identity['token']);
			if ((int)($result['status'] ?? 0) === 401)
			{
				$this->writeConfig('Registered', 0);
				$registration = $this->registerInternal();
				if (empty($registration['ok']))
					return $registration;
				$result = $this->client->request('POST', 'report', $payload, $identity['token']);
			}
			$this->recordResult($result, !empty($result['ok']));
			if (!empty($result['ok'])) $this->verifyDomain($identity);
			return $result;
		}
		catch (Throwable $exception)
		{
			$result = array('ok' => false, 'status' => 0, 'error' => 'local_error', 'data' => array());
			$this->recordResult($result, false);
			if (function_exists('xAddToLog'))
				\xAddToLog('Telemetry report failed: ' . $exception->getMessage(), 'telemetry');
			return $result;
		}
	}

	private function ensureIdentity(): array
	{
		$id = trim((string)($this->config['Telemetry_InstallationID'] ?? ''));
		if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id))
		{
			$id = self::uuid();
			$this->writeConfig('InstallationID', $id);
		}

		$token = trim((string)($this->config['Telemetry_Token'] ?? ''));
		if (!preg_match('/^hsi_[a-f0-9]{64}$/', $token))
		{
			$token = 'hsi_' . bin2hex(random_bytes(32));
			$this->writeConfig('Token', $token);
		}

		$installedAt = (int)($this->config['Telemetry_InstalledAt'] ?? 0);
		if ($installedAt <= 0)
		{
			$installedAt = time();
			$this->writeConfig('InstalledAt', $installedAt);
		}
		if ($this->domain === '')
			throw new \RuntimeException('Telemetry domain is empty');
		$storedDomain = self::normalizeDomain((string)($this->config['Telemetry_Domain'] ?? ''));
		$domainChanged = $storedDomain !== '' && $storedDomain !== $this->domain;
		if ($domainChanged)
		{
			$this->writeConfig('Registered', 0);
			$this->writeConfig('DomainProof', '');
			$this->writeConfig('DomainVerifiedUntil', 0);
			$this->writeConfig('DomainProofAttemptAt', 0);
		}
		$this->writeConfig('Domain', $this->domain);

		return array(
			'id' => $id,
			'token' => $token,
			'installed_at' => $installedAt,
			'domain_changed' => $domainChanged,
		);
	}

	private function verifyDomain(array $identity): void
	{
		// Verification must never change the successful heartbeat outcome.
		try
		{
			$now = time();
			if ((int)($this->config['Telemetry_DomainVerifiedUntil'] ?? 0) > $now + 86400
				|| (int)($this->config['Telemetry_DomainProofAttemptAt'] ?? 0) > $now - 600)
				return;
			$this->writeConfig('DomainProofAttemptAt', $now);
			$payload = array('operation' => 'challenge', 'installation_id' => $identity['id'], 'domain' => $this->domain);
			$result = $this->client->request('POST', 'domain-verification', $payload, $identity['token']);
			$data = $result['data'] ?? array();
			if (!empty($result['ok']) && ($data['state'] ?? '') === 'challenge'
				&& is_string($data['nonce'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $data['nonce'])
				&& (int)($data['expires_at'] ?? 0) > $now
				&& (int)$data['expires_at'] <= time() + DomainProofDocument::CHALLENGE_LIFETIME + DomainProofDocument::CLOCK_SKEW)
			{
				$this->writeConfig('DomainProof', json_encode(array(
					'installation_id' => $identity['id'], 'domain' => $this->domain,
					'nonce' => $data['nonce'], 'expires_at' => (int)$data['expires_at'],
				), JSON_THROW_ON_ERROR));
				$payload['operation'] = 'verify';
				$result = $this->client->request('POST', 'domain-verification', $payload, $identity['token']);
				$data = $result['data'] ?? array();
				$this->writeConfig('DomainProof', '');
			}
			$verified = !empty($result['ok']) && ($data['state'] ?? '') === 'verified'
				&& (int)($data['verified_until'] ?? 0) > $now
				&& (int)$data['verified_until'] <= time() + DomainProofDocument::LIFETIME + DomainProofDocument::CLOCK_SKEW;
			if ($verified)
			{
				$this->writeConfig('DomainVerifiedUntil', (int)$data['verified_until']);
				$this->storePublicMetrics($data['public_metrics'] ?? null);
			}
			$state = $verified ? '' : (string)($data['state'] ?? 'proof_collector_unavailable');
			$this->writeConfig('DomainProofError', preg_match('/^[a-z_]{1,64}$/', $state) ? $state : ($verified ? '' : 'proof_failed'));
		}
		catch (Throwable)
		{
			try { $this->writeConfig('DomainProofError', 'proof_local_error'); } catch (Throwable) {}
		}
	}

	private function dailyPayload(array $identity, ?array $publicStats): ?array
	{
		$now = time();
		$sequence = intdiv($now, 86400);
		$stored = json_decode((string)($this->config['Telemetry_ReportPayload'] ?? ''), true);
		if (
			is_array($stored)
			&& (int)($stored['sequence'] ?? 0) === $sequence
			&& (string)($stored['installation_id'] ?? '') === $identity['id']
			&& (string)($stored['domain'] ?? '') === $this->domain
		)
		{
			$share = $this->sharesPublicStats();
			if (($stored['stats_consent'] ?? null) !== $share || (!$share && array_key_exists('public_stats', $stored)))
				return null;
			return $stored;
		}

		$payload = array(
			'schema_version' => self::SCHEMA_VERSION,
			'installation_id' => $identity['id'],
			'domain' => $this->domain,
			'version' => Application::version(),
			'reported_at' => $now,
			'sequence' => $sequence,
			'stats_consent' => $this->sharesPublicStats(),
		);
		if ($this->sharesPublicStats() && $publicStats !== null)
			$payload['public_stats'] = $publicStats;
		$encoded = json_encode(
			$payload,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
		);
		$this->writeConfig('ReportPayload', $encoded);
		return $payload;
	}

	private function sharesPublicStats(): bool
	{
		$demoFlag = strtolower(trim((string)(
			$this->config['demo_mode']
			?? $this->config['Demo_Mode']
			?? '0'
		)));
		$isDemo = in_array($demoFlag, array('1', 'true', 'yes', 'on'), true);
		return !$isDemo && !empty($this->config['Telemetry_SharePublicStats']);
	}

	private function recordResult(array $result, bool $registered): void
	{
		$this->writeConfig('LastAttemptAt', time());
		$this->writeConfig('LastStatus', (int)($result['status'] ?? 0));
		$this->writeConfig('LastError', (string)($result['error'] ?? ''));
		$this->writeConfig('NextAttemptAt', time() + 86400);
		$this->storeDnsState($result['data'] ?? array());
		if (!empty($result['ok']))
		{
			$this->writeConfig('LastSuccessAt', time());
			if ($registered)
				$this->writeConfig('Registered', 1);
			$this->storePublicMetrics($result['data']['public_metrics'] ?? null);
		}
	}

	private function storeDnsState(mixed $data): void
	{
		if (!is_array($data))
			return;
		$status = (string)($data['dns_status'] ?? '');
		if (!in_array($status, array('matched', 'mismatch', 'unresolved', 'invalid'), true))
			return;
		MetricRegistry::gauge('dns_backlog', $status === 'matched' ? 0.0 : 1.0);
		$this->writeConfig('DnsStatus', $status);
		$this->writeConfig('DnsCheckedAt', max(0, (int)($data['dns_checked_at'] ?? 0)));
		$error = (string)($data['dns_error_code'] ?? '');
		$this->writeConfig('DnsErrorCode', preg_match('/^[a-z0-9_]{0,64}$/', $error) ? $error : 'dns_error');
	}

	private function storePublicMetrics(mixed $metrics): void
	{
		if (!is_array($metrics))
			return;

		$processed = $metrics['processed'] ?? null;
		$platforms = filter_var($metrics['platforms'] ?? null, FILTER_VALIDATE_INT);
		$updatedAt = filter_var($metrics['updated_at'] ?? null, FILTER_VALIDATE_INT);
		try { $processed=TelemetryAmount::metric($processed); }
		catch (\InvalidArgumentException) { return; }
		if ($platforms === false || $platforms < 0)
			return;

		$encoded = json_encode(array(
			'processed' => $processed,
			'processed_currency' => 'USD',
			'platforms' => (int)$platforms,
			'updated_at' => $updatedAt !== false && $updatedAt > 0 ? (int)$updatedAt : time(),
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($encoded))
			$this->writeConfig('PublicMetrics', $encoded);
	}

	private function writeConfig(string $property, mixed $value): void
	{
		$this->db->replace('Cfg', array(
			'Module' => 'Telemetry',
			'Prop' => $property,
			'Val' => $value,
		));
		$this->config['Telemetry_' . $property] = $value;
	}

	private static function uuid(): string
	{
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}

	private static function normalizeDomain(string $domain): string
	{
		$domain = strtolower(trim($domain));
		if (str_contains($domain, '://'))
			$domain = (string)(parse_url($domain, PHP_URL_HOST) ?: '');
		$domain = preg_replace('/:\d+$/', '', $domain) ?? '';
		$domain = rtrim($domain, '.');
		if (strlen($domain) > 253 || !preg_match('/^[a-z0-9.-]+$/', $domain))
			return '';
		return $domain;
	}
}
