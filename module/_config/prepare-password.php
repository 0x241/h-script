<?php

declare(strict_types=1);

// Standalone so a host without a shell can receive just the locally prepared file.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 1 || stream_isatty(STDIN)) exit(64);

// Use portable bcrypt for the initial login. The server can upgrade it on login.
$input = stream_get_contents(STDIN, 75);
if ($input === false) exit(74);
$password = preg_replace('/\r?\n\z/', '', $input);
if ($password === '' || strlen($password) > 72 || trim($password) !== $password
	|| strpbrk($password, "\0\r\n") !== false) exit(64);

$hash = password_hash($password, PASSWORD_BCRYPT);
umask(0077);
$path = __DIR__ . '/pass';
$file = @fopen($path, 'xb');
if (!$file) exit(73);
$written = fwrite($file, $hash) === strlen($hash) && fflush($file);
if (!fclose($file) || !$written) {
	unlink($path);
	exit(74);
}
