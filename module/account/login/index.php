<?php

use HScript\Template\View;

require_once('module/auth.php');

// PHP already decoded the outer query parameter. Keep the route's own escapes intact.
$returnUrl = loginReturnUrl(_IN('URL') ?? _RQ('url'));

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

	if (View::sendedForm('', 'login_frm'))
	{
		View::checkFormSecurity('login_frm');

		// _IN trims whitespace, which must invalidate a one-time code.
		$gaCode = $_POST['GA'] ?? '';
		if ($gaCode === '')
			$gaCode = $_POST['GACode'] ?? '';
		View::setError($uid = opLoginPrepare(_IN('Login'), _IN('Pass'), $gaCode), 'login_frm');
		View::setError(opLogin($uid, $returnUrl, false, false, _IN('Remember')), 'login_frm');
		View::showInfo('*Error');
	}

} 
catch (FormAbortException $e)
{
}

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

View::showPage();

?>
