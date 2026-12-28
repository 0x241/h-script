<?php

declare(strict_types=1);

use HScript\Database\Connection;
use HScript\Security\LoginTotp;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

set_exception_handler(function (Throwable $e) {
	fwrite(STDERR, "TEST FAILURE: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
	exit(1);
});

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/module/lib.php';
require_once __DIR__ . '/fixtures/login_ga.php';

final class LoginGaTestDb extends Connection
{
	public array $users = array();
	public array $updates = array();
	public array $counts = [];
	private int $affected = 0;

	public function query($query, $params = null): int
	{
		[$key, $minute, $now, $limit] = $params;
		$count = $this->counts[$key][$minute] ?? 0;
		$this->counts[$key][$minute] = min($limit, $count + 1);
		$this->affected = $count === 0 ? 1 : ($count < $limit ? 2 : 0);
		return 0; // No auto-increment column in ApiRateLimits.
	}

	public function affCount(): int
	{
		return $this->affected;
	}

	public function delete($table, $filter = '', $params = null, $order = '', $limit = ''): int
	{
		return 0;
	}

	public function select($table, $fields = '*', $where = '', $params = null, $order = '', $limit = '', $group = ''): array
	{
		return array('table' => $table, 'fields' => $fields, 'where' => $where, 'params' => $params);
	}

	public function fetch1Row($query): ?array
	{
		$login = (string)($query['params'][0] ?? '');
		return $this->users[$login] ?? null;
	}

	public function update($table, $fields, $where = '', $whereFormat = '', $params = null): int
	{
		$this->updates[] = array('table' => $table, 'fields' => $fields, 'params' => $params);
		$uid = (int)($params[0] ?? 0);
		foreach ($this->users as $login => &$user)
		{
			if ((int)$user['uID'] === $uid)
			{
				if (isset($fields['uBFC=']))
				{
					$user['uBFC'] = min((int)$user['uBFC'] + 1, 2147483647);
				}
				if (isset($fields['uPass']))
				{
					$user['uPass'] = $fields['uPass'];
				}
			}
		}
		return 1;
	}
}

$db = new LoginGaTestDb();
$ga = new GoogleAuthenticator();
$secret = 'JBSWY3DPEHPK3PXP';
$validTotp = $ga->getCode($secret);
$password = 'correct-user-password';
$passwordHash = hashPassword($password);

$db->users['victim-ga'] = array(
	'uID' => 42,
	'uLogin' => 'victim-ga',
	'uPass' => $passwordHash,
	'aGA' => $secret,
	'aFailedLoginThreshold' => null,
	'uBFC' => 0,
);

$db->users['normal-user'] = array(
	'uID' => 7,
	'uLogin' => 'normal-user',
	'uPass' => $passwordHash,
	'aGA' => null,
	'aFailedLoginThreshold' => null,
	'uBFC' => 0,
);

$_cfg = array(
	'Const_Salt' => 'synthetic-salt',
	'Sec_BFC' => 3,
);

require_once $root . '/module/account/login/lib.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
	$checks++;
	if (!$condition) throw new RuntimeException($message);
};

// 1. Attacker submits valid TOTP as password without knowing account password
// Must be rejected with login_not_found and increment uBFC
$result = opLoginPrepare('victim-ga', $validTotp);
$assert($result === 'login_not_found', 'TOTP in password field must be rejected; got: ' . var_export($result, true));
$assert($db->users['victim-ga']['uBFC'] === 1, 'Failed password attempt with TOTP must increment uBFC; got: ' . $db->users['victim-ga']['uBFC']);

// 2. Attacker submits wrong password with valid TOTP code in gaCode
$result = opLoginPrepare('victim-ga', 'wrong-password', $validTotp);
$assert($result === 'login_not_found', 'Wrong password with valid TOTP must be rejected; got: ' . var_export($result, true));
$assert($db->users['victim-ga']['uBFC'] === 2, 'Failed attempt with wrong password must increment uBFC; got: ' . $db->users['victim-ga']['uBFC']);

// 3. User submits correct password with wrong TOTP code
// Must return GA_wrong and increment uBFC
$result = opLoginPrepare('victim-ga', $password, loginFixtureWrongCode($ga, $secret));
$assert($result === 'GA_wrong', 'Wrong TOTP code must return GA_wrong; got: ' . var_export($result, true));
$assert($db->users['victim-ga']['uBFC'] === 3, 'Failed TOTP code attempt must increment uBFC; got: ' . $db->users['victim-ga']['uBFC']);

// 4. User submits correct password with empty TOTP code
// Must return GA_wrong and increment uBFC
$result = opLoginPrepare('victim-ga', $password, '');
$assert($result === 'GA_wrong', 'Empty TOTP code must return GA_wrong; got: ' . var_export($result, true));
$assert($db->users['victim-ga']['uBFC'] === 4, 'Empty TOTP code attempt must increment uBFC; got: ' . $db->users['victim-ga']['uBFC']);

// 5. User submits correct password AND valid TOTP code
// Must succeed and return user ID
$accepted = $ga->getCode($secret);
$result = opLoginPrepare('victim-ga', $password, $accepted);
$assert($result === 42, 'Correct password and valid TOTP code must return UID; got: ' . var_export($result, true));

$_SESSION = [];
$_GS['client_ip'] = '192.0.2.42';
$assert(opLoginPrepare('victim-ga', $password, $accepted) === 'GA_wrong', 'TOTP reused in a new session');
$assert($db->users['victim-ga']['uBFC'] === 5, 'Replayed TOTP must increment uBFC once');

// Fill both possible minutes so a rollover cannot invalidate the login assertion.
$start = time();
foreach ([$start, $start + 60] as $minute)
	for ($i = 1; $i <= 30; ++$i)
		LoginTotp::allowAttempt($db, $i, $_GS['client_ip'], $minute);
$assert(opLoginPrepare('victim-ga', $password, $ga->getCode($secret)) === 'login_not_found', 'GA source limit ignored');
$assert($db->users['victim-ga']['uBFC'] === 6, 'Throttled login must increment uBFC once');

// 6. Normal user without GA logs in with just password
$counts = $db->counts;
$result = opLoginPrepare('normal-user', $password);
$assert($result === 7, 'Normal user login must succeed with password; got: ' . var_export($result, true));

// 7. Normal user fails with wrong password
$result = opLoginPrepare('normal-user', 'wrong-pass');
$assert($result === 'login_not_found', 'Normal user wrong password must fail; got: ' . var_export($result, true));
$assert($db->users['normal-user']['uBFC'] === 1, 'Normal user failure must increment uBFC');
$assert($db->counts === $counts, 'Password-only login touched GA limits');

// Fixed synthetic step with a leading zero. Exercise both edges of the skew window.
$now = 1710000090;
$code = '011551';
foreach (['11551', '0011551', '+11551', '11551e0', "011551\n", ' 011551', '０１１５５１', 11551, [$code]] as $invalid)
	$assert(!LoginTotp::verifyOnce($db, 42, $secret, $invalid, $now), 'Malformed TOTP accepted');
$assert(!LoginTotp::verifyOnce($db, 42, $secret, $code, $now - 60), 'Out-of-window code accepted');
$assert(LoginTotp::verifyOnce($db, 42, $secret, $code, $now - 30), 'Next step with leading zero rejected');
$assert(!LoginTotp::verifyOnce($db, 42, $secret, $code, $now + 30), 'Replay across minute boundary');
$assert(LoginTotp::verifyOnce($db, 43, $secret, $code, $now + 30), 'Previous step blocked for a different account');
$assert(LoginTotp::verifyOnce($db, 42, $secret, $ga->getCode($secret, intdiv($now, 30) + 1), $now + 30), 'Fresh step blocked');

$limits = new LoginGaTestDb();
for ($i = 1; $i <= 10; ++$i)
	$assert(LoginTotp::allowAttempt($limits, 42, "192.0.2.$i", $now), 'Account throttled early');
$assert(!LoginTotp::allowAttempt($limits, 42, '192.0.2.11', $now), 'New source bypassed account limit');
for ($i = 1; $i <= 30; ++$i)
	$assert(LoginTotp::allowAttempt($limits, $i, '192.0.2.100', $now), 'Source throttled early');
$assert(!LoginTotp::allowAttempt($limits, 31, '192.0.2.100', $now), 'New account bypassed source limit');
$assert(LoginTotp::allowAttempt($limits, 42, '192.0.2.100', $now + 60), 'Limits did not expire');

echo "Login GA authentication tests passed: $checks checks.\n";
