<?php

use HScript\Template\View;

require_once('module/auth.php');

try
{
	$submitted = View::sendedForm();
	if ($submitted)
		View::checkFormSecurity();

	if (!_uid())
		goToURL(moduleToLink('account/login') . '?url=' . urlencode(moduleToLink()));

	if ($submitted)
	{
		if ($_GS['demo'] and ($_user['uLevel'] < 99) and (_uid() <= 3))
			View::showInfo('*Denied');

		// Read the untrimmed code, as on the login form.
		$code = $_POST['GA'] ?? '';
		if ($code === '')
			$code = $_POST['GACode'] ?? '';
		$result = opChangeMailPrepare(_IN('NewMail'), _IN('Pass'), $code);
		View::setError($result);
		if (!$result)
			View::showInfo('*Error');
		if ($_cfg['Account_ChangeMailConfirm'])
			View::showInfo('Saved', moduleToLink('confirm') . '?need_confirm');
		View::showInfo('Completed', moduleToLink('account'));
	}
}
catch (FormAbortException $e)
{
}

$_GS['vmodule'] = 'account';
View::showPage();
