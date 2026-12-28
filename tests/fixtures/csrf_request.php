<?php

// Local CLI-server fixture only: no DB, users, gateways or production entrypoint.
if (PHP_SAPI !== 'cli-server' || getenv('H_SCRIPT_SECURITY_REQUEST_TEST') !== '1') {
	http_response_code(404); exit;
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use HScript\Security\SessionCsrf;
use HScript\Template\View;
use HScript\Update\ConfiguratorCsrf;

// Only the form guard is under test, not financial execution or a database.
function _uid() { return 1; }

session_start();
$_GS['module'] = 'synthetic';
$_GS['root_url'] = getRootURL(hsIsHttpsRequest());
$_IN = $_POST;
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/rotate') {
	if (!startSessionSafely(true)) { http_response_code(500); exit; }
} elseif ($path === '/session') {
	if (!SessionCsrf::validRequest($_POST['session_csrf'] ?? null)) { http_response_code(403); exit; }
	$_SESSION['writes'] = ($_SESSION['writes'] ?? 0) + 1;
} elseif ($path === '/form') {
	View::checkFormSecurity('synthetic');
	$_SESSION['writes'] = ($_SESSION['writes'] ?? 0) + 1;
} elseif ($path === '/financial') {
	\HScript\Finance\FinancialForm::check('synthetic', 'synthetic');
	// A downstream callback probe must never run for a rejected request.
	(static function () { $_SESSION['callbacks'] = ($_SESSION['callbacks'] ?? 0) + 1; })();
} elseif ($path === '/cfg' || $path === '/cfg-download') {
	try {
		$path === '/cfg' ? ConfiguratorCsrf::consume($_POST['csrf'] ?? null) : ConfiguratorCsrf::validate($_POST['csrf'] ?? null);
	} catch (Throwable) { http_response_code(403); exit; }
	if ($path === '/cfg') $_SESSION['writes'] = ($_SESSION['writes'] ?? 0) + 1;
} elseif ($path !== '/tokens' && $path !== '/state') {
	http_response_code(404); exit;
}
$result = array('writes' => $_SESSION['writes'] ?? 0, 'callbacks' => $_SESSION['callbacks'] ?? 0);
if ($path === '/tokens' || $path === '/rotate') {
	preg_match('/value="([a-f0-9]+)"/', View::getFormCert('synthetic'), $match);
	$result += array('session_csrf' => SessionCsrf::token(), '__Cert' => $match[1], 'csrf' => ConfiguratorCsrf::token());
}
header('Content-Type: application/json');
echo json_encode($result, JSON_THROW_ON_ERROR);
