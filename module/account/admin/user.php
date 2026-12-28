<?php

use HScript\Account\AdminUserStatus;
use HScript\Util\StringHelper;

use HScript\Template\View;

$_auth = 90;
require_once('module/auth.php');

$table = 'Users';
$id_field = 'uID';
$out_link = moduleToLink('account/admin/users');

try
{
	if (View::sendedForm('login', 'impersonate'))
	{
		View::checkFormSecurity('impersonate');
		if ($_GS['demo'] && (int)$_user['uLevel'] < 99)
			View::showInfo('*Denied');
		useLib('account/login');
		$result = opLogin(_INN('uID'), '', false, true);
		if (is_string($result))
		{
			http_response_code(403);
			View::setError($result, 'impersonate');
		}
	}

	if (View::sendedForm())
	{
		View::checkFormSecurity();
		
		useLib('account/register');
		$a = $_IN;
		// fromGPC trims input, which would silently accept non-canonical values.
		$state = $_POST['uState'] ?? null;
		if (is_array($_IN['uBTS'] ?? null))
			$_IN['uBTS'] = ''; // Keep the error form scalar.
		if (!($id = $a[$id_field]))
		{
			if (isset($_POST['uState']) && !AdminUserStatus::accepts($state, 0))
				View::setError('state_wrong');
			View::setError($id = opRegisterPrepare($a, true));
			View::showInfo('Added', moduleToLink() . "?id=$id");
		}
		
		if ($_GS['demo'] and ($_user['uLevel'] < 99))
		{
			if ($id <= 3)
				View::showInfo('*Denied');
			$a['uLevel'] = 1;
		}
		$actor_level = (int)$_user['uLevel'];
		$target = $db->fetch1Row($db->select('Users', 'uLevel, uState', 'uID=?d', array($id)));
		$requested_level = filter_var($a['uLevel'] ?? null, FILTER_VALIDATE_INT);
		if (!$target || $requested_level === false || $requested_level < 1 || $requested_level > 99
			|| ($actor_level < 99 && ((int)$target['uLevel'] >= $actor_level || $requested_level >= $actor_level)))
		{
			http_response_code(403);
			View::setError('access_denied');
		}

		if (!AdminUserStatus::accepts($state, (int)$target['uState']))
		{
			unset($_IN['uState']);
			View::setError('state_wrong');
		}
		View::setError(opRegisterUserCheck($a, $id, true));
		// Owners must confirm their own address through the account form too.
		$self = (int)$id === _uid();
		if ($self && $a['uMail'] !== $_user['uMail'])
			goToURL(moduleToLink('account/change_mail'));
		$a['uMode'] = View::normalizeTemplateMode($a['uMode'] ?? '');
		if (!empty($_IN['uMode']) && !View::templateModeExists($a['uMode']))
			View::setError('mode_wrong');
		// Omit both columns for a reserved row, even if another editor just changed its state.
		$statusFields = $state === '4' ? '' : ', uState';
		if ($state === '2')
		{
			$a['uBTS'] = AdminUserStatus::parseDeadline($_POST['uBTS'] ?? null, View::getLang(), time());
			if ($a['uBTS'] === null)
				View::setError('bdate_wrong');
			$statusFields .= ', uBTS';
		}
		$fields = 'uGroup, uLogin, ' . ($self ? '' : 'uMail, ') .
			'uLevel, uLang, uMode, uTheme, uRef, uBFC, uWDDisable' . $statusFields .
			StringHelper::valueIf($a['uPass'] ?? null, ', uPass, uPTS') . StringHelper::valueIf($a['uPIN'] ?? null, ', uPIN');
		if ($actor_level < 99)
			$db->update($table, $a, $fields, 'uID=?d and uLevel<?d', array($id, $actor_level));
		else
			$db->update($table, $a, $fields, 'uID=?d', array($id));
		if ($id)
			View::showInfo('Saved', $out_link . "?id=$id");
		View::showInfo('*Error');
	}

} 
catch (FormAbortException $e)
{
}

if (!isset($_GET['add']))
{
	if (_GETN('id'))
		$el = $db->fetch1Row($db->select("$table LEFT JOIN AddInfo ON auID=uID LEFT JOIN Users U ON U.uID=Users.uRef", 
		"$table.*, AddInfo.*, U.uLogin as uRef", "$table.$id_field=?d", array(_GETN('id'))));
	if (!$el)
		goToURL(moduleToLink() . '?add');
	View::stampArrayToStr($el, 'uLTS');
	$lang = View::getLang();
	$el['uBTS'] = AdminUserStatus::displayDeadline((string)$el['uBTS'], $lang);
	View::setPage('deadline_example', AdminUserStatus::displayDeadline(timeToStamp(time() + HS2_UNIX_DAY), $lang));
	View::setPage('el', $el, 2);
	$langs = array();
	$lang_str = is_array($_cfg['UI__Langs']) ? implode("\n", $_cfg['UI__Langs']) : $_cfg['UI__Langs'];
	$clean_langs = preg_split('/[\r\n]+/', $lang_str, -1, PREG_SPLIT_NO_EMPTY);
	foreach ($clean_langs as $l) {
		$l = trim($l);
		if ($l !== '') {
			$langs[$l] = strtoupper($l);
		}
	}
	View::setPage('langs', $langs);
	View::setPage('currs', $db->fetchIDRows($db->select('Currs LEFT JOIN Wallets ON wcID=cID and wuID=?d',
		'*', '', array($el['uID']), 'cID'), false, 'cID'));
//	$ips = $db->fetchRows($db->select('Hist', 'hIP, hTS', "hOper='LOGIN' and huID=?d", array($el['uID']), 'hTS desc', '10'));
//	View::stampTableToStr($ips, 'hTS');
//	View::setPage('ips', $ips);
}

View::showPage();

?>
