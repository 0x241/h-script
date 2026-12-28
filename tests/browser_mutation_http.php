<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run inside the local app image with --network none. The only HTTP peer is a
// temporary loopback PHP server using the real CSRF classes and form guard.
$socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
if (!$socket) throw new RuntimeException($message);
$address = stream_socket_get_name($socket, false);
fclose($socket);
$root = dirname(__DIR__);
$log = tempnam(sys_get_temp_dir(), 'csrf-request-');
$process = proc_open(array(PHP_BINARY, '-S', $address, $root . '/tests/fixtures/csrf_request.php'),
	array(0 => array('pipe', 'r'), 1 => array('file', $log, 'a'), 2 => array('file', $log, 'a')), $pipes,
	$root, array_merge(getenv(), array('H_SCRIPT_SECURITY_REQUEST_TEST' => '1')));
if (!is_resource($process)) throw new RuntimeException('Cannot start local request fixture');
$cookie = '';
$cases = 0;
$request = static function (string $path, string $method = 'GET', string $body = '', array $headers = array()) use ($address, &$cookie): array {
	$curl = curl_init('http://' . $address . $path);
	$responseHeaders = array();
	curl_setopt_array($curl, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_TIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => array_merge($headers, $cookie ? array('Cookie: ' . $cookie) : array()),
		CURLOPT_HEADERFUNCTION => static function ($handle, $line) use (&$cookie, &$responseHeaders) {
			$responseHeaders[] = $line;
			if (stripos($line, 'Set-Cookie: PHPSESSID=') === 0) $cookie = explode(';', trim(substr($line, 12)))[0];
			return strlen($line);
		}));
	if ($method === 'POST') curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
	$text = curl_exec($curl);
	if ($text === false) throw new RuntimeException(curl_error($curl));
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	curl_close($curl);
	return array($status, json_decode($text, true), $responseHeaders);
};
$assert = static function (bool $ok, string $label) use (&$cases): void {
	if (!$ok) throw new RuntimeException($label);
	$cases++;
};
try {
	$ready = false;
	for ($i = 0; $i < 100; $i++) {
		$probe = @stream_socket_client('tcp://' . $address, $error, $message, 0.05);
		if ($probe) { fclose($probe); $ready = true; break; }
		usleep(20000);
	}
	if (!$ready) throw new RuntimeException('Request fixture did not start');
	$origin = 'Origin: http://' . $address;
	$type = 'Content-Type: application/x-www-form-urlencoded';
	foreach (array('/session' => 'session_csrf', '/form' => '__Cert', '/cfg' => 'csrf') as $path => $field) {
		[, $tokens] = $request('/tokens');
		$token = $tokens[$field];
		$before = $tokens['writes'];
		$valid = $field . '=' . $token;
		foreach (array('', $field . '=bad', $field . '[]=bad', $field . '=bad&' . $valid,
			$valid . '&' . $field . '=bad', $valid . '&' . $valid, $valid . '&%20' . $field . '=bad') as $body) {
			[$status] = $request($path, 'POST', $body, array($type));
			$assert($status === 403, $path . ': missing, array or duplicate token accepted');
		}
		foreach (array(array($type, 'Origin: https://attacker.invalid'), array($type, 'Sec-Fetch-Site: cross-site'),
			array($type, $origin, 'Sec-Fetch-Site: cross-site')) as $headers) {
			[$status] = $request($path, 'POST', $valid, $headers);
			$assert($status === 403, $path . ': cross-origin request with valid token accepted');
		}
		[$status] = $request($path . '?' . $valid . '&_method=POST', 'GET', '', array('X-HTTP-Method-Override: POST'));
		$assert($status === ($path === '/form' ? 405 : 403), $path . ': GET method override accepted');
		[, $state] = $request('/state');
		$assert($state['writes'] === $before, $path . ': a rejected request mutated state');
		// A rejected attempt must not consume the legitimate token. Missing Origin
		// and real multipart are both supported, including ordinary array controls.
		$boundary = 'synthetic-csrf-boundary';
		$multipart = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$token\r\n--$boundary--\r\n";
		[$status, $state] = $request($path, 'POST', $multipart, array('Content-Type: multipart/form-data; boundary=' . $boundary));
		$assert($status === 200 && $state['writes'] === $before + 1, $path . ': legitimate absent-Origin multipart rejected');
		[$status, $state] = $request($path, 'POST', $valid, array($type, $origin));
		if ($path === '/session') {
			$assert($status === 200 && $state['writes'] === $before + 2, 'Repeatable session token was consumed');
		} else {
			$assert($status === 403, $path . ': one-time token replay accepted');
			[, $state] = $request('/state');
			$assert($state['writes'] === $before + 1, $path . ': replay mutated state');
		}
	}
	[, $tokens] = $request('/tokens');
	foreach (array('Origin: https://attacker.invalid', $origin) as $header) {
		[$status] = $request('/cfg-download', 'POST', 'csrf=' . $tokens['csrf'], array($type, $header));
		$assert($status === ($header === $origin ? 200 : 403), 'Configurator repeatable download validation failed');
	}
	[$status] = $request('/cfg-download', 'POST', 'csrf=' . $tokens['csrf'], array($type));
	$assert($status === 200, 'Configurator validation unexpectedly consumed token');
	$previousCookie = $cookie;
	[$status, $rotated] = $request('/rotate');
	$assert($status === 200 && $cookie !== $previousCookie && $rotated['writes'] === $tokens['writes'],
		'Production rotation must change the session ID and retain unrelated state');
	foreach (array('/session' => 'session_csrf', '/form' => '__Cert', '/cfg' => 'csrf') as $path => $field) {
		[$status] = $request($path, 'POST', $field . '=' . $tokens[$field], array($type));
		$assert($status === 403, $path . ': token survived genuine session rotation');
		[$status] = $request($path, 'POST', $field . '=' . $rotated[$field], array($type, $origin));
		$assert($status === 200, $path . ': fresh same-origin URL-encoded token rejected');
	}
	[, $financial] = $request('/tokens');
	$financialBody = http_build_query(array('session_csrf' => $financial['session_csrf'],
		'financial_key' => str_repeat('a', 48), '__Cert' => $financial['__Cert']));
	[$status, $state] = $request('/financial', 'POST', $financialBody, array($type, $origin));
	$assert($status === 200 && $state['callbacks'] === 1, 'Initial financial form authorization failed');
	// The initial call consumed the one-time certificate and cached its identity.
	// Exercise duplicate raw keys in both orders on that cached authorization.
	foreach (array($financialBody . '&__Cert=bad', '__Cert=bad&' . $financialBody,
		$financialBody . '&__Cert=' . $financial['__Cert']) as $body) {
		[$status] = $request('/financial', 'POST', $body, array($type, $origin));
		$assert($status === 403, 'Cached financial authorization accepted duplicate certificate');
		[, $state] = $request('/state');
		$assert($state['callbacks'] === 1, 'Rejected financial request invoked downstream callback');
	}
	[$status, $state] = $request('/financial', 'POST', $financialBody, array($type));
	$assert($status === 200 && $state['callbacks'] === 2, 'Legitimate financial form replay was broken');
	[, $fresh] = $request('/rotate');
	$stale = str_replace($financial['session_csrf'], $fresh['session_csrf'], $financialBody);
	[$status] = $request('/financial', 'POST', $stale, array($type, $origin));
	[, $state] = $request('/state');
	$assert($status === 403 && $state['callbacks'] === 2, 'Cached form authorization survived rotation');
	echo "Browser mutation HTTP tests passed ($cases assertions; loopback-only, no database).\n";
} finally {
	proc_terminate($process);
	fclose($pipes[0]);
	proc_close($process);
	unlink($log);
}
