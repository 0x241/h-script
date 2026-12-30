<?php

use HScript\Template\View;

require_once('module/auth.php');

// PHP already decoded the outer query parameter. Keep the route's own escapes intact.
$returnUrl = loginReturnUrl(_IN('URL') ?? _RQ('url'));
$gaStep = false;
$restart = false;

try 
{
	if (View::sendedForm('', 'return_admin'))
	{
		View::checkFormSecurity('return_admin');
		$impersonator_id = intval($_SESSION['_impersonator_uid'] ?? 0);
		$impersonator = $impersonator_id > 0 ? opReadUser($impersonator_id) : array();
		if (!$impersonator or (intval($impersonator['uLevel'] ?? 0) < 90) or (intval($impersonator['uState'] ?? 0) != 1))
		{
			unset(
				$_SESSION['_impersonator_uid'],
				$_SESSION['_impersonator_login'],
				$_SESSION['_impersonator_started']
			);
			View::showInfo('*Denied', moduleToLink('cabinet'));
		}
		View::setError(opLogin($impersonator_id, moduleToLink('admin'), true, false, false, false), 'return_admin');
	}

	if (View::sendedForm('logout', 'logout'))
	{
		View::checkFormSecurity('logout');
		opLoginOut('user');
		View::showInfo('LogOut', moduleToLink('index'));
	}

	if (_uid())
		goToURL(loginDestination($returnUrl));

	// Only the server-side, short-lived password step can open this page.
	$step = $_GET['step'] ?? '';
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && in_array($step, ['2fa', 'restart'], true))
	{
		header('Cache-Control: private, no-store');
		[$returnUrl, $gaStep, $error] = loginGaPage(time(), $step === 'restart');
		$restart = !$gaStep;
		if ($restart && $error !== '')
			View::setError($error, 'login_frm', false);
		$retry = $_SESSION['_login_ga']['retry'] ?? null;
		if ($gaStep && in_array($retry, ['GA_wrong', 'captcha_wrong'], true))
			View::setError($retry, 'login_ga_frm', false);
	}

	$loginUid = null;
	if (View::sendedForm('', 'login_frm'))
	{
		View::checkFormSecurity('login_frm');
		loginClearGa();
		$remember = _IN('Remember');
		$result = opLoginPrepare(_IN('Login'), _IN('Pass'), deferGa: true);
		View::setError($result, 'login_frm');
		if (is_array($result))
		{
			$_SESSION['_login_ga'] = $result + ['url' => $returnUrl, 'remember' => (bool)$remember];
			// Post/Redirect/Get. Refreshing the code page must never resend credentials.
			goToURL(moduleToLink('account/login') . '?step=2fa');
		}
		else
			$loginUid = $result;
	}
	elseif (View::sendedForm('', 'login_cancel_frm'))
	{
		View::checkFormSecurity('login_cancel_frm');
		[$returnUrl] = loginGaPage(time());
		loginGaRestart($returnUrl, '', time());
		http_response_code(303);
		goToURL(moduleToLink('account/login') . '?step=restart');
	}
	elseif (View::sendedForm('', 'login_ga_frm'))
	{
		$gaStep = true;
		$pending = $_SESSION['_login_ga'] ?? null;
		$returnUrl = ($pending['ip'] ?? null) === $_GS['client_ip'] ? loginReturnUrl($pending['url'] ?? '') : '';
		View::checkFormSecurity('login_ga_frm');
		$remember = $_SESSION['_login_ga']['remember'] ?? false;
		// _IN trims whitespace, which must invalidate a one-time code.
		$gaCode = $_POST['GA'] ?? '';
		if ($gaCode === '')
			$gaCode = $_POST['GACode'] ?? '';
		$loginUid = loginFinishGa($gaCode, time());
		if ($loginUid === 'GA_wrong')
		{
			// Only the error label survives. A reload must not submit or charge the code again.
			http_response_code(303);
			goToURL(moduleToLink('account/login') . '?step=2fa');
		}
		if (is_string($loginUid))
		{
			loginGaRestart($returnUrl, $loginUid, time());
			http_response_code(303);
			goToURL(moduleToLink('account/login') . '?step=restart');
		}
	}
	if (is_int($loginUid))
	{
		View::setError(opLogin($loginUid, $returnUrl, false, false, $remember), 'login_frm');
		View::showInfo('*Error');
	}

} 
catch (FormAbortException $e)
{
	if ($gaStep && $e->getMessage() === 'captcha_wrong' && !empty($_SESSION['_login_ga']['retry']))
	{
		$_SESSION['_login_ga']['retry'] = 'captcha_wrong';
		http_response_code(303);
		goToURL(moduleToLink('account/login') . '?step=2fa');
	}
}

$gaStep = $gaStep && isset($_SESSION['_login_ga']);
$controlUrl = moduleToLink('account/login');
if ($gaStep || $restart)
	$controlUrl .= $gaStep ? '?step=2fa' : '?step=restart';
elseif ($returnUrl !== '')
	$controlUrl .= '?url=' . rawurlencode($returnUrl);
View::setPage('login_control_url', $controlUrl, 0);
View::setPage('login_ga', $gaStep, 0);
View::setPage('login_ga_retry', !empty($_SESSION['_login_ga']['retry']), 0);
View::setPage('url', $returnUrl, 0);

$demoAccessAccount = array();
if (!empty($_GS['demo']))
{
	$login = trim((string)($_cfg['demo_access_admin_login'] ?? ''));
	$password = trim((string)($_cfg['demo_access_admin_password'] ?? ''));
	if ($login !== '' && $password !== '')
		$demoAccessAccount = array('login' => $login, 'password' => $password);
}
View::setPage('demo_access_account', $demoAccessAccount, 0);

// External authentication providers may resume the originally requested URL.
$_SESSION['_go_after_login'] = $returnUrl;

require_once 'module/hsid/pages.php';
hsIdPanel('login');
View::showPage();

?>
