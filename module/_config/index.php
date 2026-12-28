<?php

use HScript\Update\ConfiguratorRouteRegistry;
use HScript\Security\ConfiguratorSecurity;
use HScript\Observability\CorrelationContext;
use HScript\Update\ConfiguratorCsrf;

error_reporting(7);
startSessionSafely();
require_once __DIR__ . '/translations.php';
require_once __DIR__ . '/password.php';
CorrelationContext::setActorClass(!empty($_SESSION['cfg_logged']) ? 'administrator' : 'public');

$_SESSION['cfg_lang'] = cfg_language();

$cfgSecurity = new ConfiguratorSecurity(dirname(__DIR__, 2));
$cfgClientIp = $cfgSecurity->clientIp();
try
{
	$cfgSecurity->assertAllowed($cfgClientIp);
}
catch (Throwable $exception)
{
	$cfgSecurity->audit('access', 'blocked', $cfgClientIp, array('reason' => 'cidr'));
	http_response_code(403);
	header('Content-Type: text/plain; charset=UTF-8');
	echo cfg_t('configurator.index.configurator_access_is_denied_for_this_address');
	exit;
}

$pass = cfgPasswordRead();
if ($pass === null)
{
	unset($_SESSION['cfg_logged'], $_SESSION['_cfg_csrf']);
	http_response_code(503);
	header('Cache-Control: no-store');
	header('Content-Type: text/plain; charset=UTF-8');
	echo cfg_t('configurator.index.configurator_protection_is_temporarily_unavailable');
	exit;
}

// Reject both pre-upgrade login flags and sessions created with a previous password.
if (isset($_SESSION['cfg_logged']) && $_SESSION['cfg_logged'] !== hash('sha256', $pass))
	unset($_SESSION['cfg_logged'], $_SESSION['_cfg_csrf']);

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && isset($_POST['cfg_preference']))
{
	try { ConfiguratorCsrf::consume($_POST['csrf'] ?? null); }
	catch (Throwable)
	{
		http_response_code(403);
		exit;
	}
	$preference = $_POST['cfg_preference'];
	$value = $_POST['value'] ?? null;
	if ($preference === 'lang' && is_string($value) && in_array($value, \HScript\Template\View::translationLanguages(), true))
		$_SESSION['cfg_lang'] = $value;
	elseif ($preference === 'theme' && in_array($value, array('light', 'dark'), true))
		$_SESSION['cfg_theme'] = $value;
	else
	{
		http_response_code(400);
		exit;
	}
	$section = $_POST['return_section'] ?? 'modules';
	if (!is_string($section) || !in_array($section, ConfiguratorRouteRegistry::keys(), true)
		|| !in_array('GET', ConfiguratorRouteRegistry::get($section)['methods'], true))
		$section = 'modules';
	if (empty($_SESSION['cfg_logged'])) $section = 'login';
	header('Location: ?' . rawurlencode($section), true, 303);
	exit;
}

function getMsg()
{
	return '' . (isset($_SESSION['cfg_info_message']) ? $_SESSION['cfg_info_message'] : '');
}

function addMsg($s, bool $error = false)
{
	if (!isset($_SESSION['cfg_info_message']))
		$_SESSION['cfg_info_message'] = '';
	$_SESSION['cfg_info_message'] .= "$s<br>";
	$_SESSION['cfg_info_error'] = !empty($_SESSION['cfg_info_error']) || $error;
}

function showMsg()
{
	if ($s = getMsg())
	{
		unset($_SESSION['cfg_info_message']);
		echo '<div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm font-bold text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100">' . $s . '</div>';
	}
}

if (empty($_SESSION['cfg_logged']))
	if (!isset($_GET['login']))
		goToURL($_cfg['cfg_link'] . '?login');

if (!$_cfg['cfg_link'])
	$_GET['setup'] = 1;
foreach (ConfiguratorRouteRegistry::keys() as $m)
	if (isset($_GET[$m]))
	{
		$route = ConfiguratorRouteRegistry::get($m);
		$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
		if (!in_array($method, $route['methods'], true))
		{
			header('Allow: ' . implode(', ', $route['methods']));
			http_response_code(405);
			exit;
		}
		if ($method === 'POST' && $route['mutates_server_state'])
		{
			try
			{
				$rate = $cfgSecurity->consumeRateLimit('route-' . $m, $cfgClientIp, $m === 'login' ? 10 : 60, $m === 'login' ? 300 : 60);
				if (!$rate['allowed'])
				{
					$cfgSecurity->audit('rate_limit', 'blocked', $cfgClientIp, array('route' => $m));
					header('Retry-After: ' . (int)$rate['retry_after']);
					http_response_code(429);
					addMsg(cfg_t('configurator.index.too_many_requests_try_again_later'), true);
					goToURL($_cfg['cfg_link'] . '?' . $m);
				}
			}
			catch (Throwable $exception)
			{
				$cfgSecurity->audit('rate_limit', 'error', $cfgClientIp, array('route' => $m));
				http_response_code(503);
				header('Content-Type: text/plain; charset=UTF-8');
				echo cfg_t('configurator.index.configurator_protection_is_temporarily_unavailable');
				exit;
			}
		}
		include("module/_config/$m.php");
		exit;
	}
	
include("module/_config/modules.php");

?>
