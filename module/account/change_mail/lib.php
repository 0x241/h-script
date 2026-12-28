<?php

use HScript\Security\LoginTotp;
use HScript\Template\View;
use HScript\Util\StringHelper;

// A mailed confirmation is valid only for the login and credentials that authorized it.
function opChangeMailProof($usr, $mail)
{
	return hash_hmac('sha256', serialize(['CHGMAIL', (int)$usr['uID'], $usr['uMail'],
		$usr['uPass'], $usr['aGA'], $mail]), $_SESSION['_lsess']);
}

function opChangeMailPrepare($mail, $pass, $code = '')
{
	global $db, $_cfg, $_GS, $_user;
	$uid = _uid();
	if (!$uid || $uid !== (int)$_user['uID'] || empty($_SESSION['_lsess']))
		return false;
	if (!is_string($pass) || !verifyPasswordWithLegacyDigest($pass, $_user['uPass'], $_cfg['Const_Salt']))
		return 'pass_not_found';
	if (!is_string($mail) || StringHelper::sEmpty($mail))
		return 'mail_empty';
	if (!validMail($mail))
		return 'mail_wrong';
	if ($db->count('Users', 'uID<>?d and uMail=?', array($uid, $mail)) > 0)
		return 'mail_used';

	if (!empty($_user['aGA']))
	{
		$now = time();
		if (!LoginTotp::allowAttempt($db, $uid, $_GS['client_ip'], $now)
			|| !LoginTotp::verifyOnce($db, $uid, $_user['aGA'], $code, $now))
			return 'GA_wrong';
	}

	$proof = opChangeMailProof($_user, $mail);
	if ($_cfg['Account_ChangeMailConfirm'])
	{
		useLib('confirm');
		return opConfirmPrepare($uid, 'CHGMAIL', ['mail' => $mail, 'proof' => $proof], '', $mail);
	}
	return opChangeMail($uid, $mail, $proof);
}

function opChangeMailAuthorizedUser($uid, $mail, $proof)
{
	if (!_uid() || _uid() !== (int)$uid || empty($_SESSION['_lsess']) || !is_string($mail) || !is_string($proof))
		return false;
	$usr = opReadUser($uid);
	if (!$usr || (int)$usr['uState'] !== 1 || !hash_equals(opChangeMailProof($usr, $mail), $proof))
		return false;
	return $usr;
}

function opChangeMailClaim(array $op, array $params)
{
	if (($params['oper'] ?? '') !== 'CHGMAIL' || ($params['module'] ?? '') !== 'account/change_mail'
		|| ($params['mname'] ?? '') !== 'changemail'
		|| !opChangeMailAuthorizedUser($op['huID'], $params['mail'] ?? null, $params['proof'] ?? null))
		return 'oper_wrong';
	return opConfirmClaim($op) ? true : 'code_used';
}

function opChangeMail($uid, $mail, $proof = null)
{
	// Re-read the account after claiming the code, also covering direct changes.
	$usr = opChangeMailAuthorizedUser($uid, $mail, $proof);
	if (!$usr)
		return false;
	global $db, $_cfg;
	if ($db->count('Users', 'uMail=? and uID<>?d', array($mail, $uid)) > 0)
		View::showInfo('*AlreadyUsed', moduleToLink('account/change_mail') . '?already_used');
	$a = array('uMail' => $mail);
	if ($_cfg['Const_NoLogins'])
		$a['uLogin'] = $mail;
	$db->update('Users', $a, '', 'uID=?d', array($uid));
	opAddHist('CHG_MAIL', $uid);
	View::SendMailToUser($mail,
		'MailChanged', 
		opUserConsts($usr),
		$usr['uLang']
	);
	return true;
}

function opChangeMailConfirm($uid, $params)
{
	if (opChangeMail($uid, $params['mail'] ?? '', $params['proof'] ?? null))
		View::showInfo('Completed', moduleToLink('account/change_mail') . '?done');
	return 'oper_wrong';
}

?>