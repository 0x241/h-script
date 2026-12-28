<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Security\BrowserMutation;

require dirname(__DIR__) . '/vendor/autoload.php';

$cases = 0;
$check = static function (bool $expected, array $server, string $body = '', string $field = 'session_csrf', string $root = 'https://fixture.invalid/app/') use (&$cases): void {
	if (BrowserMutation::check($server, $root, $field, $body) !== $expected)
		throw new RuntimeException('Browser mutation case failed: ' . ($cases + 1));
	$cases++;
};
$post = array('REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=UTF-8');
$check(true, $post, 'session_csrf=token'); // no Origin is legitimate, still needs a token at the caller
$check(false, array_replace($post, array('REQUEST_METHOD' => 'GET', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST')));
$check(true, $post + array('HTTP_ORIGIN' => 'https://fixture.invalid'));
$check(true, $post + array('HTTP_ORIGIN' => 'https://FIXTURE.invalid:443'));
foreach (array('http://fixture.invalid', 'https://fixture.invalid:444', 'https://attacker.invalid', 'null', '',
	'https://fixture.invalid/', 'https://fixture.invalid?x=1', 'https://fixture.invalid#x',
	'https://a@fixture.invalid', "https://fixture.invalid\n", 'https://fixture.invalid https://attacker.invalid') as $origin)
	$check(false, $post + array('HTTP_ORIGIN' => $origin));
$check(false, $post + array('HTTP_SEC_FETCH_SITE' => 'cross-site'));
$check(false, $post + array('HTTP_ORIGIN' => 'https://fixture.invalid', 'HTTP_SEC_FETCH_SITE' => 'cross-site'));
foreach (array('same-origin', 'same-site', 'none') as $site)
	$check(true, $post + array('HTTP_ORIGIN' => 'https://fixture.invalid', 'HTTP_SEC_FETCH_SITE' => $site));
foreach (array('session_csrf', '__Cert', 'csrf') as $field)
{
	$check(true, $post, $field . '=valid', $field);
	foreach (array($field . '=bad&' . $field . '=valid', $field . '=valid&' . $field . '=bad',
		$field . '=valid&' . $field . '=valid', $field . '[]=valid', $field . '[x]=valid',
		$field . '=bad&%20' . $field . '=valid', $field . '=bad&' . rawurlencode($field) . '=valid') as $body)
		$check(false, $post, $body, $field);
}
$check(false, $post, 'session.csrf=valid');
$check(false, $post, 'session+csrf=valid');
$check(true, $post, 'ids[]=1&ids[]=2&session_csrf=valid'); // ordinary array controls remain supported
$multipart = array_replace($post, array('CONTENT_TYPE' => 'multipart/form-data; boundary=fixture'));
$check(true, $multipart + array('HTTP_ORIGIN' => 'https://fixture.invalid'));
$check(false, $multipart + array('HTTP_ORIGIN' => 'https://attacker.invalid'));

// The root is produced by the existing trusted-proxy policy, never by this guard
// interpreting forwarded headers a second time.
$oldProxy = getenv('TRUSTED_PROXY_CIDRS');
try {
	putenv('TRUSTED_PROXY_CIDRS=127.0.0.1/32');
	$_SERVER = $post + array('REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'fixture.invalid',
		'SCRIPT_NAME' => '/rw.php', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_ORIGIN' => 'https://fixture.invalid');
	if (!hsIsHttpsRequest()) throw new RuntimeException('Trusted proxy HTTPS was not resolved');
	if (!BrowserMutation::valid('csrf')) throw new RuntimeException('Trusted proxy same-origin request rejected');
	$cases++;
	$_SERVER['HTTP_HOST'] = 'www.fixture.invalid:8443';
	$_SERVER['HTTP_ORIGIN'] = 'https://www.fixture.invalid:8443';
	if (!BrowserMutation::valid('csrf')) throw new RuntimeException('Request authority lost www or port');
	$cases++;
	$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
	if (hsIsHttpsRequest()) throw new RuntimeException('Untrusted forwarded HTTPS was accepted');
	if (BrowserMutation::valid('csrf')) throw new RuntimeException('Untrusted forwarded Origin accepted');
	$cases++;
	$_SERVER['HTTP_X_FORWARDED_HOST'] = 'attacker.invalid';
	$_SERVER['HTTP_ORIGIN'] = 'http://attacker.invalid';
	if (BrowserMutation::valid('csrf')) throw new RuntimeException('Forwarded Host overrode request authority');
	$cases++;
} finally {
	$oldProxy === false ? putenv('TRUSTED_PROXY_CIDRS') : putenv('TRUSTED_PROXY_CIDRS=' . $oldProxy);
}
echo "Browser mutation tests passed ($cases cases).\n";
