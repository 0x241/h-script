<?php

use HScript\Template\View;

require_once('module/auth.php');

$sms = $_SESSION['_confirm_sms'] ?? null;
$uid = _uid() ?: ($sms['uid'] ?? 0);

try
{

	if (View::sendedForm('resend', 'resend'))
	{
		View::checkFormSecurity('resend');
		if (!$uid)
			View::showInfo('*Denied');
		opConfirmResend($uid);
	}

	if (View::sendedForm())
	{
		View::checkFormSecurity();

		$code = _IN('Code') ?? '';
		if (!is_string($code))
			View::setError('code_not_found');
		$code = trim($code);
		if ($code === '' && is_array($parts = _IN('CodePart'))) {
			if (count($parts) !== 6 || count(array_filter($parts, 'is_string')) !== 6)
				View::setError('code_not_found');
			$code = implode('', $parts);
		}
		if ($code === '')
			View::setError('code_empty');

		$short = preg_match('/^[0-9]{6}$/D', $code);
		if ($short) {
			if (!$sms || !$uid || (int)$uid !== $sms['uid'])
				View::setError('code_not_found');
			$registration = $sms['oper'] === 'REG';
			$id = $sms['id'];
			if (!$registration)
				View::setError($a = opConfirmConsumeOperation($code));
		} else {
			// Some email links allow a new session. Mail changes require the original login.
			if (strlen($code) < 32 || strlen($code) > 60)
				View::setError('code_not_found');
			$memo = opConfirmCodeMemo($code);
			$op = $db->fetch1Row($db->select('Hist', '*', 'hOper=? and hMemo=?', array('CONFIRM', $memo)));
			if (!$op && $memo !== $code)
				$op = $db->fetch1Row($db->select('Hist', '*', 'hOper=? and hMemo=?', array('CONFIRM', $code)));
			$uid = (int)($op['huID'] ?? 0);
			$a = strToArray($op['hParams'] ?? '');
			if (!$uid || (_uid() && _uid() !== $uid) || ($a['channel'] ?? 'email') !== 'email'
				|| !empty($a['tel']) || ($a['oper'] ?? '') === 'OPER' || ($a['module'] ?? '') === 'balance/oper')
				View::setError('code_not_found');
			if ($op['hTag'])
				View::setError('code_used');
			if ($_cfg['Confirm_Expire'] > 0 && subStamps($op['hTS']) > $_cfg['Confirm_Expire'] * HS2_UNIX_MINUTE)
				View::setError('code_expired');
			if ($_cfg['Confirm_DifIP'] && $_GS['client_ip'] != $op['hIP'])
				View::setError('dif_ip');
			if (empty($a['oper']))
				View::setError('oper_wrong');
			$id = (int)$op['hID'];
			$registration = ($a['module'] ?? '') === 'account/register' && strtolower($a['mname'] ?? '') === 'register';
			if ($a['oper'] === 'CHGMAIL') {
				useLib('account/change_mail');
				View::setError(opChangeMailClaim($op, $a));
			} elseif (!$registration && !opConfirmClaim($op))
				View::setError('code_used');
		}
		if ($registration) {
			useLib('account/register');
			$registered = opRegisterConfirmCode($id, $short ? $code : null);
			View::setError($registered);
			if ($registered !== true)
				View::showInfo('*Error');
		}
		// Some handlers redirect. Release only the challenge that was just consumed.
		opConfirmReleaseSms($id);
		if (!isset($_SESSION['_confirm_sms'])) {
			unset($_SESSION['_confirm_code_mode']);
			unset($_SESSION['_confirm_back'], $_SESSION['_login_notice']);
		}
		if ($registration) {
			if (!empty($_cfg['Account_RegLogin'])) {
				useLib('account/login');
				opLogin($uid, '');
			}
			View::showInfo('Completed', moduleToLink('account/register') . '?done');
		}
		View::setError($e = opConfirmTry($uid, $a));
		if ($e)
			View::showInfo('Completed', moduleToLink() . '?done');
		View::showInfo('*Error');
	}
}
catch (FormAbortException $e)
{
}

// Never infer an account from a code submitted to this form.
$owner = _uid();
$invalidContext = null;
$mail = !$sms && $owner ? opConfirmPendingMail($owner, $invalidContext) : null;
$canResend = $sms
	? ($owner ? $owner === $sms['uid'] : $sms['oper'] === 'REG')
	: $mail !== null;
$kind = $mail ? (strToArray($mail['hParams'])['oper'] ?? '') : '';
$context = match ($kind) {
	'REG' => 'register',
	'RSTPASS' => 'recovery',
	'CHGMAIL' => 'change_mail',
	'SECLOGIN', 'BFLOGIN' => $kind,
	default => $invalidContext ?? $_SESSION['_login_notice'] ?? $_SESSION['_confirm_back'] ?? '',
};
View::setPage('confirm_can_resend', $canResend, 0);
View::setPage('confirm_context', $context, 0);
View::showPage();

?>
