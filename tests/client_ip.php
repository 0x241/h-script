<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Http\ClientIp;

require dirname(__DIR__) . '/vendor/autoload.php';

$trusted = '127.0.0.1/32,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16';
$assertSame = static function ($expected, $actual, string $case): void
{
	if ($expected !== $actual)
		throw new RuntimeException($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
};

$assertSame('203.0.113.8', ClientIp::resolve(array(
	'REMOTE_ADDR' => '203.0.113.8',
	'HTTP_X_FORWARDED_FOR' => '198.51.100.20',
), $trusted), 'untrusted remote ignores forwarded headers');

$assertSame('198.51.100.20', ClientIp::resolve(array(
	'REMOTE_ADDR' => '172.20.0.5',
	'HTTP_X_FORWARDED_FOR' => '198.51.100.20',
), $trusted), 'trusted docker proxy');

$assertSame('198.51.100.20', ClientIp::resolve(array(
	'REMOTE_ADDR' => '172.20.0.5',
	'HTTP_X_FORWARDED_FOR' => '192.0.2.99, 198.51.100.20, 10.0.0.4',
), $trusted), 'rightmost untrusted address wins');

$edge = [
	'REMOTE_ADDR' => '172.20.0.5',
	'HTTP_CF_CONNECTING_IP' => '198.51.100.21',
	'HTTP_X_FORWARDED_FOR' => '198.51.100.21, 203.0.113.9',
];
$previousEdges = getenv('CLOUDFLARE_PROXY_CIDRS');
try {
	putenv('CLOUDFLARE_PROXY_CIDRS');
	$assertSame('203.0.113.9', ClientIp::resolve($edge, $trusted), 'ordinary proxy uses the forwarded chain');
	$assertSame('127.0.0.1', ClientIp::resolve(['REMOTE_ADDR'=>'127.0.0.1','HTTP_CF_CONNECTING_IP'=>'198.51.100.21'], $trusted), 'no implicit edge');
	putenv('CLOUDFLARE_PROXY_CIDRS=172.20.0.5/32');
	$assertSame('198.51.100.21', ClientIp::resolve($edge, $trusted), 'explicit edge');
	$assertSame('172.20.0.5', ClientIp::resolve($edge, '127.0.0.1/32'), 'edge must also be trusted');
	$edge['REMOTE_ADDR'] = '172.20.0.6';
	$assertSame('203.0.113.9', ClientIp::resolve($edge, $trusted), 'different proxy');
	$edge['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, invalid';
	$assertSame('172.20.0.6', ClientIp::resolve($edge, $trusted), 'invalid chain is discarded');
} finally {
	putenv($previousEdges === false ? 'CLOUDFLARE_PROXY_CIDRS' : 'CLOUDFLARE_PROXY_CIDRS=' . $previousEdges);
}

$assertSame('2001:db8::7', ClientIp::resolve(array(
	'REMOTE_ADDR' => '172.20.0.5',
	'HTTP_X_REAL_IP' => '2001:0DB8:0000:0000:0000:0000:0000:0007',
), $trusted), 'trusted real ip fallback');

$assertSame(true, ClientIp::isForwardedHttps(array(
	'REMOTE_ADDR' => '172.20.0.5',
	'HTTP_X_FORWARDED_PROTO' => 'https',
), $trusted), 'trusted forwarded https');

$assertSame(false, ClientIp::isForwardedHttps(array(
	'REMOTE_ADDR' => '203.0.113.8',
	'HTTP_X_FORWARDED_PROTO' => 'https',
), $trusted), 'untrusted forwarded https');

$assertSame(true, ClientIp::isForwardedHttps(array(
	'REMOTE_ADDR' => '172.20.0.5',
	'HTTP_X_FORWARDED_SSL' => 'on',
), $trusted), 'trusted forwarded ssl');

$previousTrustedProxyCidrs = getenv('TRUSTED_PROXY_CIDRS');
putenv('TRUSTED_PROXY_CIDRS');
try
{
	$assertSame('172.20.0.5', ClientIp::resolve(array(
		'REMOTE_ADDR' => '172.20.0.5',
		'HTTP_X_FORWARDED_FOR' => '198.51.100.25',
	)), 'default trust excludes private networks');
	$assertSame(false, ClientIp::isForwardedHttps(array(
		'REMOTE_ADDR' => '172.20.0.5',
		'HTTP_X_FORWARDED_PROTO' => 'https',
	)), 'default trust rejects private proxy HTTPS header');
}
finally
{
	if ($previousTrustedProxyCidrs === false) putenv('TRUSTED_PROXY_CIDRS');
	else putenv('TRUSTED_PROXY_CIDRS=' . $previousTrustedProxyCidrs);
}

echo "Client IP component tests passed.\n";
