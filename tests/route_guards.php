<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Security\OAuthState;
use HScript\Security\SessionCsrf;
use HScript\Template\View;
use HScript\Update\ConfiguratorCsrf;

require dirname(__DIR__) . '/vendor/autoload.php';
$cases = require __DIR__ . '/fixtures/mutation_cases.php';

// Component contracts only. The disposable application suite is responsible
// for controller dispatch, actual roles, selection, demo and response codes.
$checks = 0;
$route = 'sessions';
$assert = static function (bool $ok, string $case) use (&$checks, &$route): void {
	if (!$ok) throw new RuntimeException("$route: $case");
	$checks++;
};
$issue = static function (string $scope): string {
	if (!preg_match('/value="([a-f0-9]{64})"/', View::getFormCert($scope), $match))
		throw new RuntimeException('Certificate not issued');
	return $match[1];
};
$server = array('HTTP_HOST' => 'fixture.invalid', 'REMOTE_ADDR' => '127.0.0.1',
	'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'http://fixture.invalid');
$_SERVER = $server;
$assert(startSessionSafely(), 'start');
$foreign = SessionCsrf::token();
$otherCert = $issue('login_frm');
$assert(resetSessionSafely(), 'reset');
$session = SessionCsrf::token();
$assert($session !== $foreign && !SessionCsrf::valid($foreign), 'foreign session');

$route = 'account/login';
$_POST = array('__Cert' => $otherCert);
$assert(!View::consumeFormCertificate('login_frm'), 'prior session certificate');

foreach ($cases as $route => $case)
{
	[, $kind] = $case;
	$_GS['module'] = $route;
	if ($kind === 'oauth' || $kind === 'editor') continue;
	$button = match ($kind) {
		'bulk', 'ticket-list' => View::getFormName() . '_btndel',
		'ticket-receipt', 'ticket-create' => View::getFormName() . '_btncreate',
		default => $case[2] ?? null,
	};
	[$scope, $suffix] = $button === null ? array(View::getFormName(), '') : explode('_btn', $button, 2);
	if (in_array($kind, array('pin', 'preference', 'message', 'ticket-receipt'), true)
		|| str_starts_with($kind, 'financial'))
	{
		foreach (array(null, '', array($session), $foreign) as $bad)
			$assert(!SessionCsrf::validRequest($bad), 'invalid session token');
		foreach (array('REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://other.invalid',
			'HTTP_SEC_FETCH_SITE' => 'cross-site') as $key => $value)
		{
			$_SERVER = array($key => $value) + $server;
			$assert(!SessionCsrf::validRequest($session), $key);
		}
		$_SERVER = $server;
		$assert(SessionCsrf::validRequest($session) && SessionCsrf::validRequest($session), 'repeatable session token');
	}
	// The user ticket list has no issuing UI. Do not manufacture an acceptance case.
	if ($kind === 'pin' || $route === 'tickets') continue;
	$cert = $issue($scope);
	$wrong = $issue('unrelated');
	foreach (array(null, 'invalid', array($cert), $wrong, $otherCert) as $bad)
	{
		$_POST = array('__Cert' => $bad);
		$assert(!View::consumeFormCertificate($scope), 'invalid form token');
	}
	$_POST = array('__Cert' => $cert);
	foreach (array('GET', 'PUT', 'DELETE') as $method)
	{
		$_SERVER = array('REQUEST_METHOD' => $method, 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST') + $server;
		$_IN = $button === null ? array('ids' => array(0)) : array($button => '1');
		$assert(!View::sendedForm($suffix, $scope) && !View::consumeFormCertificate($scope), $method);
	}
	foreach (array('HTTP_ORIGIN' => 'https://other.invalid', 'HTTP_SEC_FETCH_SITE' => 'cross-site') as $key => $value)
	{
		$_SERVER = array($key => $value) + $server;
		$assert(!View::consumeFormCertificate($scope), $key);
	}
	$_SERVER = $server;
	if ($button !== null) $assert(View::sendedForm($suffix, $scope), 'valid POST marker lost');
	$assert(View::consumeFormCertificate($scope) && !View::consumeFormCertificate($scope), 'one-time certificate');
}

$route = 'account/login';
$tabs = array();
for ($i = 0; $i < 6; $i++) $tabs[] = $issue('login_frm');
$assert(!View::chkFormCert(array_shift($tabs), 'login_frm'), 'old tab not evicted');
foreach ($tabs as $token) $assert(View::chkFormCert($token, 'login_frm'), 'live tab lost');

$route = 'balance/admin/ym_api_token';
$state = str_repeat('b', 64);
foreach (array(null, array($state), 'other', $state) as $value)
{
	$_SESSION['_ym_oauth_state'] = array('token' => $state, 'expires' => time() + 600);
	$assert(OAuthState::consume($value) === ($value === $state) && !OAuthState::consume($state), 'state or replay');
}
$_SESSION['_ym_oauth_state'] = array('token' => $state, 'expires' => time() - 1);
$assert(!OAuthState::consume($state), 'expired state');
$_SESSION['_ym_oauth_state'] = array('token' => $state, 'expires' => time() + 600);
$assert(startSessionSafely(true) && !OAuthState::consume($state), 'state survived session rotation');

$route = 'configurator';
$cfg = ConfiguratorCsrf::token();
foreach (array(null, array($cfg), $session) as $bad)
{
	try { ConfiguratorCsrf::consume($bad); }
	catch (RuntimeException) { $assert(ConfiguratorCsrf::token() === $cfg, 'invalid request consumed token'); continue; }
	throw new RuntimeException('Invalid configurator token accepted');
}
ConfiguratorCsrf::validate($cfg);
ConfiguratorCsrf::consume($cfg);
$assert(ConfiguratorCsrf::token() !== $cfg, 'configurator token not consumed');
session_destroy();
echo "Route guard components passed ($checks assertions).\n";
