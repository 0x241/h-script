<?php

use HScript\Template\View;

require_once('module/auth.php');

try 
{

	if (View::sendedForm('', 'register_frm'))
	{
		View::checkFormSecurity('register_frm');

		$limit = new \HScript\Http\ApiRateLimiter($db, 10);
		if (!$limit->consume('registration', $_GS['client_ip'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown')['allowed'])
			View::setError('multi_reg', 'register_frm');
		// Refuse an unconfigured confirmation link before creating a pending account.
		if (!empty($_cfg['Account_RegConfirm']) && empty($_cfg['SMS_REG']))
		{
			useLib('confirm');
			if (opConfirmUrl() === null)
				View::showInfo('*Error');
		}
		View::setError($nuid = opRegisterPrepare($_IN), 'register_frm');
		if ($nuid > 1)
			if ($_cfg['Account_RegConfirm'])
			{
				useLib('confirm');
				if ($_cfg['SMS_REG'])
				{
					$tel = _IN('aTel');
					if (opConfirmPrepareSMS($nuid, 'REG', array('tel' => $tel), '', $tel))
						View::showInfo('Saved', moduleToLink('account/register') . '?need_confirm_sms');
					if (($_SESSION['_confirm_sms']['uid'] ?? null) === (int)$nuid)
						View::showInfo('*Error', moduleToLink('confirm'));
					View::showInfo('*Error');
				}
				$mail = _IN('uMail');
				if (opConfirmPrepare($nuid, 'REG', array('mail' => $mail), '', $mail))
					View::showInfo('Saved', moduleToLink('account/register') . '?need_confirm');
			} 
			elseif (opRegisterComplete($nuid))
				View::showInfo('Completed', moduleToLink('account/register') . '?done');
		View::showInfo('*Error');
	}

}
catch (FormAbortException $e)
{
}

View::setPage('valid_ref', _SESSION('_ref'));

// External authentication providers may resume registration from this URL.
$_SESSION['_go_after_login'] = '';

View::showPage();

?>
