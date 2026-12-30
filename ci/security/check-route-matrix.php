<?php

declare(strict_types=1);

use HScript\Update\ConfiguratorRouteRegistry;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/module/_config.php';
$cases = require $root . '/tests/fixtures/mutation_cases.php';
$matrix = json_decode(file_get_contents(__DIR__ . '/route-matrix.json'), true, 512, JSON_THROW_ON_ERROR);
if (($matrix['version'] ?? null) !== 2 || !is_array($matrix['routes'] ?? null))
	throw new RuntimeException('Route matrix format is invalid');

$rows = array();
foreach ($matrix['routes'] as $row)
{
	foreach (array('route', 'method', 'auth', 'ownership', 'demo', 'csrf', 'response') as $field)
		if (!is_string($row[$field] ?? null) || trim($row[$field]) === '' || $row[$field] === 'controller-specific')
			throw new RuntimeException('Invalid route field: ' . $field);
	$route = $row['route'];
	if ($row['auth'] === 'cookie' && !is_int($row['min_level'] ?? null))
		throw new RuntimeException('Missing cookie role: ' . $route);
	if (isset($rows[$route])) throw new RuntimeException('Duplicate route: ' . $route);
	$rows[$route] = $row;
}

$contracts = array();
foreach ($cases as $route => [$level, $kind])
{
	$controls = match ($kind) {
		'form', 'bulk', 'ticket-list', 'ticket-create' => 'form',
		'message', 'ticket-receipt', 'preference' => 'form+session',
		'pin' => 'session',
		'editor', 'oauth' => $kind,
		'financial-receipt' => 'form+financial+session',
		'financial', 'financial-bulk' => str_starts_with($route, 'balance/') ? 'form+financial' : 'financial',
	};
	$method = match ($kind) {
		'editor' => 'POST',
		'oauth' => 'GET initiation and callback',
		default => $route === 'depo/admin/stat' ? 'GET, POST report' : 'GET read, POST mutation',
	};
	$suite = str_starts_with($kind, 'ticket-') ? 'ticket' : 'route_mutations_http';
	$contracts[$route] = array($method, 'cookie', $level, $controls, $suite);
}
foreach (array('deposit', 'withdraw') as $action)
	$contracts['api/v1/' . $action] = array('GET read, POST mutation', 'bearer', null, $action, 'route_mutations_http');
foreach (array('register', 'report', 'domain-verification') as $action)
	$contracts['api/v1/installations/' . $action] = array('POST', 'installation-token', null, $action, 'route_mutations_http');
$contracts['balance/status'] = array('GET or POST callback', 'gateway-verification', null, 'gateway', 'gateway_callback_policy');
$contracts['cron'] = array('POST', 'cron-secret', null, 'cron', 'cron_authentication');
$contracts['hsid'] = array('GET read, POST mutation', 'cookie-or-public', null, 'session', 'hsid_client');
$contracts['hsid/admin'] = array('GET read, POST mutation', 'cookie', 99, 'session', 'hsid_client');
$contracts['hsid/callback'] = array('GET', 'pending-session', null, 'hsid-state', 'hsid_client');
$contracts['hsid/open'] = array('GET', 'proof-or-session', null, 'hsid-open', 'hsid_client');
$contracts['_cfg preference'] = array('POST', 'public-or-configurator-session', null, 'configurator', 'configurator_password');
$expected = array_keys($_rwlinks);
$expected[] = '_cfg preference';
foreach (ConfiguratorRouteRegistry::all() as $name => $entry)
{
	$route = '_cfg?' . $name;
	$expected[] = $route;
	$contracts[$route] = array(implode(', ', $entry['methods']), $entry['access'], null,
		$entry['mutates_server_state'] ? ($name === 'backup' ? 'configurator+download' : 'configurator') : 'none',
		$entry['mutates_server_state'] ? 'configurator_password' : null);
}
if (array_diff($expected, array_keys($rows)) || array_diff(array_keys($rows + $contracts), $expected))
	throw new RuntimeException('Route matrix or test fixtures differ from the registry');

// Keep read-only exceptions explicit. A new registry entry always needs review,
// even if its initial matrix row claims GET only.
$reads = explode(' ', 'index contact sitemap robots ajax api/v1/balance api/v1/operations api/v1/user '
	. 'api/v1/installations/domain-proof api/v1/installations/public-stats api/v1/installations/stats '
	. 'news news/show account/admin/ip_stat account/admin/ip balance balance/admin/currs refsys '
	. 'depo depo/admin/plans depo/top depo/topin depo/lastin depo/lastout depo/calc faq message udp/intro udp/rules captcha');
$browserRunner = file_get_contents($root . '/tests/update_isolated.sh');
if (!preg_match('/for suite in (.*?)\s*; do\s+docker exec --env H_SCRIPT_SESSION_MUTATION_TEST=1 .*?php "tests\/\$suite\.php"/s',
	$browserRunner, $loop))
	throw new RuntimeException('Missing isolated HTTP runner');
$httpSuites = preg_split('/\s+/', str_replace('\\', '', trim($loop[1])));
foreach (array('route_mutations_http', 'admin_bulk_demo_http') as $suite)
	if (!in_array($suite, $httpSuites, true))
		throw new RuntimeException('Missing isolated suite: ' . $suite);
$count = 0;
foreach ($rows as $route => $row)
{
	if (!isset($contracts[$route]))
	{
		if (!in_array($route, $reads, true) || $row['method'] !== 'GET' || $row['csrf'] !== 'none' || isset($row['suite']))
			throw new RuntimeException('Missing mutation contract: ' . $route);
		continue;
	}
	if (!array_key_exists('min_level', $row) ||
		array($row['method'], $row['auth'], $row['min_level'], $row['csrf'], $row['suite'] ?? null) !== $contracts[$route])
		throw new RuntimeException('Method, authentication, guard or suite mismatch: ' . $route);
	if ($row['csrf'] === 'none') continue;
	$count++;
	if ($row['suite'] !== 'ticket' && empty($matrix['responses'][$row['response']]))
		throw new RuntimeException('Undefined response contract: ' . $route);
	foreach (explode('+', $row['csrf']) as $control)
		foreach (array('reason', 'auth', 'replay') as $key)
			if (!is_string($matrix['controls'][$control][$key] ?? null) || trim($matrix['controls'][$control][$key]) === '')
				throw new RuntimeException("Missing $control.$key for $route");
	if ($row['suite'] === 'ticket')
	{
		$actions = match ($route) {
			'tickets', 'tickets/admin' => array('del'),
			'tickets/newticket' => array('create', 'answer'),
			'tickets/ticket' => array('create', 'answer', 'close', 'read_receipt'),
			'tickets/admin/ticket' => array('create', 'answer', 'close', 'read_receipt', 'create_mMail_refusal'),
		};
		if (array_diff($actions, array_keys($row['mutation_tests'] ?? array())))
			throw new RuntimeException('Missing ticket actions: ' . $route);
		foreach ($row['mutation_tests'] as $case)
			if (!preg_match('~^tests/(ticket_\w+_http)\.php:~', $case, $match) || !is_file("$root/tests/$match[1].php")
				|| !in_array($match[1], $httpSuites, true))
				throw new RuntimeException('Missing ticket test: ' . $route);
	}
	elseif (!is_file($root . '/tests/' . $row['suite'] . '.php'))
		throw new RuntimeException('Missing test: ' . $route);

	// Check controller wiring separately from the executable contracts. Ignore
	// commented-out handlers and follow the shared setup controller.
	if (str_starts_with($route, '_cfg'))
	{
		$name = $route === '_cfg preference' ? 'index' : substr($route, 5);
		$source = php_strip_whitespace("$root/module/_config/$name.php");
		if (!str_contains($source, 'ConfiguratorCsrf::consume(')
			|| ($name === 'backup' && !str_contains($source, 'ConfiguratorCsrf::validate(')))
			throw new RuntimeException('Missing configurator guard: ' . $route);
		continue;
	}
	$file = "$root/module/$route";
	$source = php_strip_whitespace(is_file("$file/index.php") ? "$file/index.php" : "$file.php");
	if ($row['auth'] === 'cookie')
	{
		if (str_contains($source, 'module/admin/setup.php'))
			$source .= php_strip_whitespace("$root/module/admin/setup.php");
		preg_match('/\$_auth\s*=\s*(\d+)\s*;/', $source, $match);
		if (!str_contains($source, 'module/auth.php') || (int)($match[1] ?? 0) !== $row['min_level'])
			throw new RuntimeException('Controller role mismatch: ' . $route);
		if ($route === 'cabinet') $source = php_strip_whitespace("$root/module/auth.php");
		if ($route === 'admin') $source = php_strip_whitespace("$root/module/admin/onstart.php");
	}
	foreach (explode('+', $row['csrf']) as $control)
	{
		$guard = match ($control) {
			'form' => 'View::checkFormSecurity(', 'session' => 'SessionCsrf::validRequest(',
			'financial' => 'FinancialForm::check(', 'editor' => 'BrowserMutation::valid(',
			'oauth' => 'OAuthState::consume(', 'cron' => 'CronAuthentication::authorized(',
			'hsid-state' => 'hsIdConsumeState(', 'hsid-open' => 'hsIdPairReturn(',
			'deposit', 'withdraw' => $control . ':write', 'gateway' => '->handleCallback(',
			'register', 'report', 'domain-verification' => 'telemetryApiBearer(',
		};
		if (!str_contains($source, $guard)) throw new RuntimeException("Missing $control guard: $route");
	}
}
echo 'Route matrix covers ' . count($rows) . " routes, $count guarded contracts including report POST.\n";
