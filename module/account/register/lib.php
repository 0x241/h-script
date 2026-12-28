<?php

use HScript\Util\StringHelper;

use HScript\Template\View;
/*
	Module: account/register
*/

function opRegisterUserCheck(&$params, $uid = 0, $from_admin = false) // !!! Pass2 must be set
{
	global $db, $_cfg;
	// PHP 8.4 strict array keys initialization
	$fields = array('aName', 'uLogin', 'uMail', 'uPass', 'Pass2', 'uPIN', 'aTel', 'uRef', 'Invite', 'aSQuestion', 'aSAnswer', 'Agree', 'aCountry');
	foreach ($fields as $f) 
	{
		if (!isset($params[$f])) 
			$params[$f] = '';
	}

	if (!$from_admin and ($_cfg['Account_UseName'] == 1) and (StringHelper::sEmpty($params['aName'])))
		return 'name_empty';
	if (!$_cfg['Const_NoLogins'])
	{	
		if (StringHelper::sEmpty($params['uLogin']))
			return 'login_empty';
		if (($_cfg['Account_MinLogin'] > 0) and (strlen($params['uLogin']) < $_cfg['Account_MinLogin']))
			return 'login_short';
		if ($_cfg['Account_LoginRegx'] and !preg_match(StringHelper::exValue('/[^\s]+/', $_cfg['Account_LoginRegx']), $params['uLogin']))
			return 'login_wrong';
	}
	if (StringHelper::sEmpty($params['uMail']))
		return 'mail_empty';
	if (!validMail($params['uMail']))
		return 'mail_wrong';
	if (StringHelper::sEmpty($params['uLogin']) or $_cfg['Const_NoLogins'])
		$params['uLogin'] = $params['uMail'];
	if (StringHelper::sEmpty($params['aName']))
		$params['aName'] = StringHelper::get1ElemL($params['uLogin'], '@');
	if (!$uid or !StringHelper::sEmpty($params['uPass']))
	{
		if (StringHelper::sEmpty($params['uPass']))
			return 'pass_empty';
		if (($_cfg['Account_MinPass'] > 0) and (strlen($params['uPass']) < $_cfg['Account_MinPass']))
			return 'pass_short';
		if ($_cfg['Account_PassRegx'] and !preg_match($_cfg['Account_PassRegx'], $params['uPass']))
			return 'pass_wrong';
		if (!$from_admin and !$uid and ($params['Pass2'] != $params['uPass']))
			return 'pass_not_equal';
		$params['uPass'] = hashPassword($params['uPass']);
		$params['uPTS'] = timeToStamp();
	}
	else
	{
		unset($params['uPass']);
		unset($params['uPTS']);
	}
	if ($uid) // from admin
	{
		if (!StringHelper::sEmpty($params['uPIN']))
		{
			if (($_cfg['Sec_MinPIN'] > 0) and (strlen($params['uPIN']) < $_cfg['Sec_MinPIN']))
				return 'pin_short';
			$params['uPIN'] = hashPassword($params['uPIN']);
		} 
		else
			unset($params['uPIN']);
	}
	if (!$from_admin)
	{
		if ($_cfg['SMS_REG'])
		{
			$params['aTel'] = preg_replace('|[^\d]|', '', (string)$params['aTel']);
			if (StringHelper::textLen($params['aTel']) < 11)
				return 'tel_wrong';
		}
	}
	if (!$from_admin and ($_cfg['Account_RegMode'] == 2) and !$params['uRef'])
		return 'ref_empty';
	if ($params['uRef'])
	{
		$ruid = $db->fetch1($db->select('Users', 'uID', 'uLogin=?', array($params['uRef'])));
		if (!$ruid)
			return 'ref_not_found';
		if ($uid and ($ruid == $uid))
			return 'ref_is_self';
	}
	else
		$ruid = 0;
	$params['uRef'] = $ruid;
	if (!$uid) // from reg
	{
		if (!$from_admin and ($_cfg['Account_RegMode'] == 3))
			return 'inv_empty'; // no invite store exists yet; fail closed until invites are validated
	}
	if (($_cfg['Sec_MinSQA'] > 0) and (!$from_admin))
	{
		if (!$params['aSQuestion'])
			return 'secq_empty';
		if (strlen($params['aSQuestion']) < $_cfg['Sec_MinSQA'])
			return 'secq_short';
		if (!$uid and StringHelper::sEmpty($params['aSAnswer']))
			return 'seca_empty';
		if (!StringHelper::sEmpty($params['aSAnswer']))
		{
			if (strlen($params['aSAnswer']) < $_cfg['Sec_MinSQA'])
				return 'seca_short';
			if ($params['aSAnswer'] == $params['aSQuestion'])
				return 'seqa_equal_secq';
			$params['aSAnswer'] = hashPassword($params['aSAnswer']);
		} 
		else
			unset($params['aSAnswer']);
	}
	// Validate the entire form before checking availability. Only the admin
	// workflow needs to know which field has a conflict.
	$loginUsed = !$_cfg['Const_NoLogins'] && $db->count('Users', 'uID<>?d and uLogin=?', array($uid, $params['uLogin'])) > 0;
	$mailUsed = $db->count('Users', 'uID<>?d and uMail=?', array($uid, $params['uMail'])) > 0;
	if ($loginUsed || $mailUsed)
		return $from_admin ? ($loginUsed ? 'login_used' : 'mail_used') : 'multi_reg';
	return true;
}

function opRegisterPrepare($params, $from_admin = false)
{
	$res = opRegisterUserCheck($params, 0, $from_admin);
	if ($res !== true)
		return $res;
	if (!$from_admin and empty($params['Agree']))
		return 'must_agree';
	
	global $_GS, $db, $_cfg;
	$client_ip = $_GS['client_ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
	$regCheck = $_cfg['Account_RegCheck'] ?? 0;
	if (!$from_admin and $regCheck)
	{
		if ($regCheck & 1)
			if ($db->count('AddInfo', 'aCIP=?', array($client_ip)))
				return 'multi_reg';
		if ($regCheck & 2)
			if (_COOKIE('active'))
				return 'multi_reg';
	}
	$params['uState'] = 0;
	$params['uLevel'] = 1;
	$params['uLang'] = $_GS['lang'] ?? 'ru';
	$params['uMode'] = $_GS['mode'] ?? '';
	$params['uTheme'] = $_GS['theme'] ?? 'dark';
	$params['aCountry'] = $params['aCountry'] ?? '';
	$params['aTel'] = $params['aTel'] ?? '';
	$params['auID'] = $db->insert('Users', $params, 
		'uLogin, uPass, uMail, uState, uLevel, uLang, uMode, uTheme, uRef');
	if (!$params['auID'])
		return false;
	$params['aCTS'] = timeToStamp();
	$params['aCIP'] = $client_ip;
	$db->insert('AddInfo', $params, 'auID, aName, aCTS, aCIP, aSQuestion, aSAnswer, aCountry, aTel');
	if (!$from_admin)
	{
		setcookie('active', $params['auID'], time() + 365 * 86400, '/'); // mark 'registered'
		$params['uID'] = $params['auID'];
		View::SendMailToAdmin(
			'NewUser',
			opUserConsts($params)
		);
	}
	return $params['auID'];
}

function opRegisterComplete($uid, $pass = '', $url = '', $defer_login = false) // $pass (for autoregister) is send to mail
{
    global $db, $_cfg;
    $result = HScript\Database\TransactionScope::run($db->link, static function () use ($uid, $pass) {
        global $db, $_cfg;
        $usr = $db->fetch1Row($db->query('SELECT * FROM Users LEFT JOIN AddInfo ON auID=uID WHERE uID=?d FOR UPDATE', [(int)$uid]));
        if (!$usr || (int)$usr['uID'] <= 1) return 'user_not_found'; // except admin ;)
        if ((int)$usr['uState'] === 1) return true;
        if ((int)$usr['uState'] !== 0) return 'not_active';
        $pin = '';
        $minPIN = $_cfg['Sec_MinPIN'] ?? 4;
        for ($i = 1; $i <= $minPIN; $i++) $pin .= rand(1, 9);
        $pin_hash = hashPassword($pin);
        if (!$db->update('Users', ['uPIN' => $pin_hash, 'uState' => 1], '', 'uID=?d AND uState=0', [(int)$uid])) return 'db_error';
        $saved = $db->fetch1Row($db->query('SELECT uState,uPIN FROM Users WHERE uID=?d FOR UPDATE', [(int)$uid]));
        if (!$saved || (int)$saved['uState'] !== 1 || !hash_equals($pin_hash, (string)$saved['uPIN'])) return 'db_error';
        opAddHist('REG', $uid);
        View::SendMailToUser($usr['uMail'] ?? '',
            'RegComplete' . StringHelper::valueIf($pass, '2'),
            opUserConsts($usr, ['pass' => $pass, 'pin' => $pin]), $usr['uLang'] ?? 'ru');
        if (isset($usr['uRef']) && ($rusr = opReadUser($usr['uRef'])) && !empty($rusr['uID']))
            View::SendMailToUser($rusr['uMail'] ?? '', 'NewRef',
                opUserConsts($rusr, ['reflogin' => $usr['uLogin'] ?? '']), $rusr['uLang'] ?? 'ru');
        opEvent('RegComplete', $uid);
        return true;
    });
    if ($result === true && !$defer_login && !$db->link->inTransaction() && !empty($_cfg['Account_RegLogin'])) {
        useLib('account/login');
        opLogin($uid, $url);
    }
    return $result;
}

function opRegisterMail($uid, $mail)
{
	$usr = opReadUser($uid);
	if (!$usr or empty($usr['uID']))
		return false;
	global $db;
	if ($db->count('Users', 'uMail=? and uID<>?d', array($mail, $uid)) > 0)
		View::showInfo('*AlreadyUsed', moduleToLink('account/change_mail') . '?already_used');
	$db->update('Users', array('uMail' => $mail), '', 'uID=?d', array($uid));
	opAddHist('REG_MAIL', $uid);
	View::SendMailToUser($mail,
		'MailChanged', 
		opUserConsts($usr),
		$usr['uLang'] ?? 'ru'
	);
	return true;
}

function opRegisterTel($uid, $tel)
{
	$usr = opReadUser($uid);
	if (!$usr or empty($usr['uID']))
		return false;
	global $db;
	if ($db->count('AddInfo', 'aTel=? and auID<>?d', array($tel, $uid)) > 0)
		View::showInfo('*AlreadyUsed', moduleToLink('account/register') . '?tel_already_used');
	$db->update('AddInfo', array('aTel' => $tel), '', 'auID=?d', array($uid));
	opAddHist('REG_TEL', $uid);
	return true;
}

/** Confirmation consumption, activation, notifications and financial event share one owner. */
function opRegisterConfirmCode($confirmation_id, ?string $smsCode = null)
{
    global $db;
    $status = HScript\Database\TransactionScope::run($db->link, static function () use ($confirmation_id, $smsCode) {
        global $db, $_cfg, $_GS;
        $op = $db->fetch1Row($db->query("SELECT * FROM Hist WHERE hID=?d AND hOper='CONFIRM' FOR UPDATE", [(int)$confirmation_id]));
        if (!$op || !(int)$op['huID']) return 'code_not_found';
        if ($op['hTag']) return 'code_used';
        if (($_cfg['Confirm_Expire'] ?? 0) > 0 && subStamps($op['hTS']) > $_cfg['Confirm_Expire'] * HS2_UNIX_MINUTE) return 'code_expired';
        if (!empty($_cfg['Confirm_DifIP']) && $_GS['client_ip'] != $op['hIP']) return 'dif_ip';
        $params = strToArray($op['hParams']);
        if (($params['oper'] ?? '') !== 'REG' || ($params['module'] ?? '') !== 'account/register' || strtolower($params['mname'] ?? '') !== 'register') return 'oper_wrong';
        if ($smsCode !== null || ($params['channel'] ?? 'email') !== 'email' || !empty($params['tel'])) {
            if ($smsCode === null) return 'code_not_found';
            useLib('confirm');
            $checked = opConfirmCheckSms($op, $params, $smsCode);
            if ($checked !== true) return $checked;
        }
        $result = opRegisterConfirm((int)$op['huID'], $params, true);
        if ($result !== true) return is_string($result) ? $result : 'oper_wrong';
        if (!$db->update('Hist', ['hTag' => 1], '', 'hID=?d AND hTag=0', [(int)$confirmation_id])) return 'db_error';
        $saved = $db->fetch1Row($db->query("SELECT hTag FROM Hist WHERE hID=?d AND hOper='CONFIRM' FOR UPDATE", [(int)$confirmation_id]));
        if (!$saved || (int)$saved['hTag'] !== 1) return 'db_error';
        return true;
    });
    return $status === false ? 'code_not_found' : $status;
}

function opRegisterConfirm($uid, $params, $defer_finish = false)
{
    global $db, $_cfg;
    $result = HScript\Database\TransactionScope::run($db->link, static function () use ($uid, $params) {
        global $db;
        $usr = $db->fetch1Row($db->query('SELECT * FROM Users LEFT JOIN AddInfo ON auID=uID WHERE uID=?d FOR UPDATE', [(int)$uid]));
        if (!$usr || (int)$usr['uID'] <= 1) return 'user_not_found';
        if ((int)$usr['uState'] === 1) return true;
        if ((int)$usr['uState'] !== 0) return 'not_active';
        $tel = $params['tel'] ?? '';
        $mail = $params['mail'] ?? '';
        if ($tel) {
            if (!opRegisterTel($uid, $tel)) return false;
        } elseif ($mail) {
            if (!opRegisterMail($uid, $mail)) return false;
        } else return false;
        return opRegisterComplete($uid, '', '', true);
    });
    if ($result === true && !$defer_finish && !$db->link->inTransaction()) {
        if (!empty($_cfg['Account_RegLogin'])) { useLib('account/login'); opLogin($uid, ''); }
        View::showInfo('Completed', moduleToLink('account/register') . '?done');
    }
    return $result;
}

?>
