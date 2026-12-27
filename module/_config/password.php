<?php

function cfgPasswordRead(): ?string
{
	// Docker links this path to the shared configuration volume.
	$path = __DIR__ . '/pass';
	if (!is_file($path) || !is_readable($path)) return null;
	$contents = @file_get_contents($path, false, null, 0, 256);
	if ($contents === false || strlen($contents) === 256) return null;
	$hash = trim($contents, " \t\r\n");

	// Keep domain-bound legacy hashes until the first verified login.
	if (preg_match('/^[a-f0-9]{32}$/D', $hash)) return $hash;
	return cfgPasswordIsModern($hash) ? $hash : null;
}

function cfgPasswordReplace(string &$previous, string $password): bool
{
	$hash = cfgPasswordHash($password);
	// Never create a password file from a web request, even if it disappeared after login.
	$file = @fopen(__DIR__ . '/pass', 'r+b');
	if (!$file) return false;
	try {
		$saved = flock($file, LOCK_EX)
			&& hash_equals($previous, trim((string)stream_get_contents($file, 256), " \t\r\n"))
			&& rewind($file)
			&& fwrite($file, $hash) === strlen($hash)
			&& ftruncate($file, strlen($hash))
			&& fflush($file);
		if ($saved) $previous = $hash;
		return $saved;
	} finally {
		fclose($file);
	}
}

function cfgPasswordAlgo()
{
	if (defined('PASSWORD_ARGON2ID')) {
		return PASSWORD_ARGON2ID;
	}
	return PASSWORD_BCRYPT;
}

function cfgPasswordHash($password)
{
	$hash = password_hash((string)$password, cfgPasswordAlgo());
	if ($hash === false) {
		xSysStop('Configurator: password hash failed');
	}
	return $hash;
}

function cfgPasswordIsModern($hash)
{
	if (!is_string($hash)) return false;
	// PHP can recognize an algorithm even if the encoded hash is incomplete.
	return match (password_get_info($hash)['algoName']) {
		'bcrypt' => preg_match('~^\$2y\$(?:0[4-9]|[12]\d|3[01])\$[./A-Za-z0-9]{53}$~D', $hash) === 1,
		'argon2i', 'argon2id' => preg_match('~^\$argon2id?\$v=19\$m=[1-9]\d*,t=[1-9]\d*,p=[1-9]\d*\$[A-Za-z0-9+/]{22}\$[A-Za-z0-9+/]{43}$~D', $hash) === 1,
		default => false,
	};
}

function cfgPasswordVerify($password, $hash, $domain)
{
	$hash = trim((string)$hash);
	if ($hash === '' || !is_string($password) || trim($password) === '') {
		return false;
	}
	if (cfgPasswordIsModern($hash)) {
		return password_verify((string)$password, $hash);
	}
	return hash_equals($hash, md5((string)$domain . (string)$password));
}

function cfgPasswordNeedsRehash($hash)
{
	if (!cfgPasswordIsModern($hash)) {
		return true;
	}
	return password_needs_rehash((string)$hash, cfgPasswordAlgo());
}
