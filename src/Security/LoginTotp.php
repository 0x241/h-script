<?php

namespace HScript\Security;

use HScript\Database\Connection;

final class LoginTotp
{
	private const ACCOUNT_LIMIT = 10;
	private const SOURCE_LIMIT = 30;

	public static function allowAttempt(Connection $db, int $uid, string $ip, int $now): bool
	{
		// Keep the same minute windows as ApiRateLimiter, even on sites without API traffic.
		$minute = intdiv($now, 60);
		$db->delete('ApiRateLimits', "arlKey LIKE 'ga:%' AND arlUpdatedAt<?d", [$now - 120], '', 100);
		return self::consume($db, "ip:$ip", $minute, $now, self::SOURCE_LIMIT)
			&& self::consume($db, "user:$uid", $minute, $now, self::ACCOUNT_LIMIT);
	}

	public static function verifyOnce(Connection $db, int $uid, string $secret, mixed $code, int $now): bool
	{
		if (!is_string($code) || !preg_match('/\A[0-9]{6}\z/', $code))
			return false;

		require_once dirname(__DIR__, 2) . '/module/account/ga/class.GoogleAuthenticator.php';
		$ga = new \GoogleAuthenticator();
		$current = intdiv($now, 30);
		$matched = null;
		for ($step = $current - 1; $step <= $current + 1; ++$step)
		{
			if (hash_equals($ga->getCode($secret, $step), $code))
				$matched = $step;
		}
		// A step has the same identity across all three acceptance windows and sessions.
		return $matched !== null
			&& self::consume($db, "step:$uid:$matched", intdiv($matched, 2), $now, 1);
	}

	private static function consume(Connection $db, string $identity, int $minute, int $now, int $limit): bool
	{
		$key = 'ga:' . hash('sha224', $identity);
		$result = $db->query(
			'INSERT INTO ApiRateLimits (arlKey, arlWindow, arlCount, arlUpdatedAt)
			 VALUES (?, ?d, 1, ?d)
			 ON DUPLICATE KEY UPDATE arlCount=LEAST(arlCount+1, ?d)',
			[$key, $minute, $now, $limit]
		);
		// INSERT returns the last ID. Affected rows are 1 for insert, 2 for increment, 0 at the cap.
		return $result !== false && $db->affCount() > 0;
	}
}
