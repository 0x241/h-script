<?php

namespace HScript\Security;

/** Extra browser-request checks; never a substitute for a session/form token. */
final class BrowserMutation
{
	public static function valid(string $field): bool
	{
		$body = self::urlEncoded($_SERVER) ? file_get_contents('php://input') : '';
		// Compare with the actual request authority, preserving www/ports. The
		// application's canonical root URL deliberately normalizes those away.
		// HTTPS uses the existing trusted-proxy policy; forwarded Host is not used.
		$target = (\hsIsHttpsRequest() ? 'https' : 'http') . '://'
			. (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
		return is_string($body) && self::check($_SERVER, $target, $field, $body);
	}

	public static function check(array $server, string $rootUrl, string $field, string $body): bool
	{
		if (($server['REQUEST_METHOD'] ?? '') !== 'POST') return false;
		// Missing Origin is supported for non-browser clients, but still needs CSRF.
		// Do not accept a cross-site fetch even when an attacker presents a token.
		if (($server['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') return false;
		if (isset($server['HTTP_ORIGIN']))
		{
			$origin = self::origin((string)$server['HTTP_ORIGIN'], true);
			if ($origin === null || $origin !== self::origin($rootUrl, false)) return false;
		}
		// PHP keeps only the last scalar value. Reject ambiguous token fields before
		// that parsed value is used. Multipart array tokens are rejected by callers;
		// this does not claim detection of raw duplicate multipart scalar fields.
		if (self::urlEncoded($server))
		{
			$count = 0;
			foreach (explode('&', $body) as $pair)
			{
				$key = urldecode(explode('=', $pair, 2)[0]);
				// Use PHP's own key normalization (including leading whitespace).
				parse_str($pair, $parsed);
				if (!array_key_exists($field, $parsed)) continue;
				if ($key !== $field || ++$count > 1) return false;
			}
		}
		return true;
	}

	private static function urlEncoded(array $server): bool
	{
		return strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0]))
			=== 'application/x-www-form-urlencoded';
	}

	private static function origin(string $url, bool $strict): ?array
	{
		if (preg_match('/[\x00-\x20\x7f]/', $url)) return null;
		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
			|| !in_array(strtolower($parts['scheme']), array('http', 'https'), true)
			|| isset($parts['user']) || isset($parts['pass'])
			|| ($strict && (isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])))) return null;
		return array(strtolower($parts['scheme']), strtolower($parts['host']),
			$parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
	}
}
