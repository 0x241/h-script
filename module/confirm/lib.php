<?php

use HScript\Database\TransactionScope;
use HScript\Util\StringHelper;
use HScript\Template\View;
/*
	Module: confirm
*/

function opConfirmGenerateCode($length = 32)
{
	global $db;

	for ($attempt = 0; $attempt < 20; $attempt++)
	{
		if ($length === 32)
			$code = bin2hex(random_bytes(16));
		elseif ($length === 6)
			$code = (string) random_int(100000, 999999);
		else
			throw new InvalidArgumentException('Unsupported confirmation code length');
		$memo = opConfirmCodeMemo($code);
		if (!$db->count('Hist', 'hOper=? and (hMemo=? or hMemo=?)', array('CONFIRM', $memo, $code)))
			return $code;
	}

	throw new RuntimeException('Unable to generate a unique confirmation code');
}

function opConfirmCodeMemo($code)
{
	global $_cfg;

	$code = trim((string) $code);
	if (!preg_match('/^(?:[0-9]{6}|[a-f0-9]{32})$/Di', $code))
		return $code;

	$key = (string) ($_cfg['sys_id'] ?? '') . "\0" . (string) ($_cfg['Const_Salt'] ?? '');
	if ($key === "\0")
		throw new RuntimeException('Confirmation code HMAC key is not configured');

	return substr(hash_hmac('sha256', $code, $key), 0, 32);
}

function opConfirmUrl(): ?string
{
	global $_cfg, $_GS;

	$domain = getenv('APP_DOMAIN');
	if (!is_string($domain) || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
		|| str_ends_with($domain, '.'))
		return null;
	$domain = strtolower($domain);
	if ($domain !== 'localhost' && !str_contains($domain, '.'))
		return null;

	// Apache can have a fixed SERVER_NAME even when the incoming Host differs.
	$host = $_SERVER['HTTP_HOST'] ?? null;
	if ($host !== null || PHP_SAPI !== 'cli' || isset($_SERVER['REQUEST_METHOD']))
	{
		if (!is_string($host) || !preg_match('/^([^:]+)(?::([1-9][0-9]{0,4}))?$/D', $host, $parts)
			|| strtolower($parts[1]) !== $domain || (int)($parts[2] ?? 0) > 65535)
			return null;
	}

	$local = in_array(strtolower((string)getenv('APP_ENV')), array('local', 'dev', 'development', 'test', 'testing'), true)
		&& ($domain === 'localhost' || $domain === '127.0.0.1' || str_ends_with($domain, '.local'));
	$https = !$local || !empty($_GS['https']) || (int)($_cfg['Sec_HTTPSMode'] ?? 0) === 1
		|| getenv('APP_HTTPS') === '1';

	// Only the configured local Docker mapping may add a non-standard port.
	$localPort = getenv('APP_PORT') ?: '8080';
	if (!$https && ($parts[2] ?? null) === $localPort)
		$domain .= ':' . $localPort;

	// Keep the router's relative path even if the site forces a scheme change.
	$route = moduleToLink('confirm', false, !empty($_GS['https']) ? 1 : 2);
	$root = trim($_GS['root_dir'] ?? '', '/');
	$path = ($root === '' ? '' : $root . '/') . ltrim($route, '/');
	if ($route === '' || str_starts_with($route, '//') || !preg_match('#^[a-zA-Z0-9_./~ -]+$#D', $path)
		|| array_intersect(array('.', '..'), explode('/', $path)))
		return null;
	return ($https ? 'https://' : 'http://') . $domain . '/' . str_replace(' ', '%20', $path);
}

function opConfirmPrepare($uid, $oper, $params = array(), $module = '', $mail = '')
{
	global $_GS;
	$url = opConfirmUrl();
	if ($url === null)
		return false;
	$usr = opReadUser($uid);
	if (!$usr['uID'])
		return false;
	$params['oper'] = $oper;
	if (!$module)
		$module = $_GS['module'];
	$params['module'] = $module;
	$params['mname'] = StringHelper::textReplace(StringHelper::cutElemR($module, '/'), '_', '');
	$params['channel'] = 'email';
	$code = opConfirmGenerateCode(32);
	opAddHist('CONFIRM', $uid, $params, opConfirmCodeMemo($code)); // tag = 0
	$sent = View::sendMailToUser(StringHelper::exValue($usr['uMail'], $mail),
		'AskConfirm' . $oper,
		opUserConsts($usr, array('code' => $code, 'url' => $url)),
		$usr['uLang']
	);
	if ($sent) {
		unset($_SESSION['_confirm_sms']);
		$_SESSION['_confirm_code_mode'] = 'long';
		// Navigation hint only. A guest email challenge never grants resend rights.
		unset($_SESSION['_login_notice']);
		$_SESSION['_confirm_back'] = match ($oper) {
			'CHGMAIL' => 'change_mail',
			'REG' => 'register',
			'RSTPASS' => 'recovery',
			default => 'login',
		};
	}
	return $sent;
}

function opConfirmPrepareSMS($uid, $oper, $params = array(), $module = '', $tel = '')
{
	global $_GS;
	// SMS carries only the numeric code and does not use the email origin.
	$usr = opReadUser($uid);
	if (!$usr['uID'])
		return false;
	$params['oper'] = $oper;
	if (!$module)
		$module = $_GS['module'];
	$params['module'] = $module;
	$params['mname'] = StringHelper::textReplace(StringHelper::cutElemR($module, '/'), '_', '');
	$params['channel'] = 'sms';
	$params['tel'] = StringHelper::exValue($usr['aTel'], $tel);
	$params['attempts'] = 0;
	$code = opConfirmGenerateCode(6);
	$id = opAddHist('CONFIRM', $uid, $params, opConfirmCodeMemo($code));
	if (!$id)
		return false;
	// A queue failure must still allow the issuing session to request a fresh code.
	$_SESSION['_confirm_sms'] = [
		'id' => (int)$id, 'uid' => (int)$uid, 'oper' => $oper, 'oid' => (int)($params['oid'] ?? 0),
		'retry_only' => true,
	];
	unset($_SESSION['_confirm_back'], $_SESSION['_login_notice']);
	$_SESSION['_confirm_code_mode'] = 'short';
	useLib('sms');
	$sent = smsPush($uid, $params['tel'], "Code: $code", '', false, 2);
	if (!is_int($sent) || $sent <= 0)
		return false;
	unset($_SESSION['_confirm_sms']['retry_only']);
	return $sent;
}

function opConfirmReleaseSms(int $id): void
{
	if (($_SESSION['_confirm_sms']['id'] ?? null) === $id)
		unset($_SESSION['_confirm_sms']);
}

function opConfirmSmsMatches(array $op, array $params): bool
{
	$sms = $_SESSION['_confirm_sms'] ?? null;
	if (!$sms || $sms['id'] !== (int)$op['hID'] || $sms['uid'] !== (int)$op['huID']
		|| ($params['channel'] ?? '') !== 'sms' || $sms['oper'] !== ($params['oper'] ?? '')
		|| empty($params['tel']) || $sms['oid'] !== (int)($params['oid'] ?? 0))
		return false;
	if ($sms['oper'] === 'REG')
		return (!_uid() || _uid() === $sms['uid']) && $sms['oid'] === 0
			&& ($params['module'] ?? '') === 'account/register' && ($params['mname'] ?? '') === 'register';
	return $sms['oper'] === 'OPER' && _uid() > 0 && _uid() === $sms['uid'] && $sms['oid'] > 0
		&& ($params['module'] ?? '') === 'balance/oper' && ($params['mname'] ?? '') === 'oper';
}

// Called with the confirmation row locked. A failed guess must commit its
// counter, so return false (TransactionScope rolls back string errors).
function opConfirmCheckSms(array $op, array $params, string $code)
{
	global $db, $_cfg, $_GS;
	if (!empty($_SESSION['_confirm_sms']['retry_only']) || !opConfirmSmsMatches($op, $params)
		|| !preg_match('/^[0-9]{6}$/D', $code))
		return 'code_not_found';
	if ($op['hTag'] || ($params['attempts'] ?? 0) >= 5)
		return 'code_used';
	$minutes = (float)($_cfg['Confirm_Expire'] ?? 0);
	$age = subStamps($op['hTS']);
	if ($age < 0 || $age >= ($minutes > 0 ? min(10, $minutes) : 10) * HS2_UNIX_MINUTE)
		return 'code_expired';
	if (!empty($_cfg['Confirm_DifIP']) && $_GS['client_ip'] != $op['hIP'])
		return 'dif_ip';
	if (hash_equals((string)$op['hMemo'], opConfirmCodeMemo($code)))
		return true;
	$params['attempts'] = (int)($params['attempts'] ?? 0) + 1;
	if (!$db->update('Hist', ['hParams' => arrayToStr($params)], '', 'hID=?d AND hTag=0', [$op['hID']]))
		return 'db_error';
	return false;
}

function opConfirmClaim(array $op): bool
{
	global $db;
	return $db->update('Hist', ['hTag' => 1], '', 'hID=?d AND huID=?d AND hOper=? AND hTag=0',
		[$op['hID'], $op['huID'], 'CONFIRM']) === 1;
}

function opConfirmConsumeOperation(string $code)
{
	global $db;
	$sms = $_SESSION['_confirm_sms'] ?? null;
	if (!$sms || $sms['oper'] !== 'OPER' || !_uid() || _uid() !== $sms['uid'])
		return 'code_not_found';
	$result = TransactionScope::run($db->link, static function () use ($db, $sms, $code) {
		$op = $db->fetch1Row($db->query(
			"SELECT * FROM Hist WHERE hID=?d AND huID=?d AND hOper='CONFIRM' FOR UPDATE",
			[$sms['id'], $sms['uid']]));
		if (!$op)
			return 'code_not_found';
		$params = strToArray($op['hParams']);
		$checked = opConfirmCheckSms($op, $params, $code);
		if ($checked !== true)
			return $checked;
		if (!$db->fetch1($db->query("SELECT oID FROM Opers WHERE oID=?d AND ouID=?d AND oState<=1
			AND (oOper='CASHOUT' OR (oOper='EX' AND ocID=1)) FOR UPDATE", [$sms['oid'], $sms['uid']])))
			return 'oper_wrong';
		return opConfirmClaim($op) ? $params : 'code_used';
	});
	return $result === false ? 'code_not_found' : $result;
}

// A restored browser session may not have a channel hint. Use the latest
// confirmation for the signed-in account, with the same checks for display and POST.
function opConfirmPendingMail(int $uid, ?string &$invalidContext = null): ?array
{
	global $db, $_cfg, $_GS;
	if ($uid < 1 || _uid() !== $uid || isset($_SESSION['_confirm_sms']))
		return null;
	$op = $db->fetch1Row($db->select('Hist', '*', 'huID=?d AND hOper=?', [$uid, 'CONFIRM'], 'hID desc', 1));
	if (!$op || $op['hTag'] || (!empty($_cfg['Confirm_DifIP']) && $_GS['client_ip'] !== $op['hIP']))
		return null;
	$age = subStamps($op['hTS']);
	if ($age < 0 || $age >= 10 * HS2_UNIX_MINUTE
		|| (!empty($_cfg['Confirm_Expire']) && $age > $_cfg['Confirm_Expire'] * HS2_UNIX_MINUTE))
		return null;
	$params = strToArray($op['hParams']);
	if (($params['channel'] ?? 'email') !== 'email' || !empty($params['tel'])
		|| ($params['oper'] ?? '') === 'OPER' || ($params['module'] ?? '') === 'balance/oper'
		|| empty($params['module']) || empty($params['oper']) || (int)($params['count'] ?? 0) >= 3)
		return null;
	if ($params['oper'] === 'CHGMAIL' || $params['module'] === 'account/change_mail')
	{
		$invalidContext = 'change_mail';
		useLib('account/change_mail');
		if ($params['module'] !== 'account/change_mail' || $params['oper'] !== 'CHGMAIL'
			|| ($params['mname'] ?? '') !== 'changemail'
			|| !opChangeMailAuthorizedUser($uid, $params['mail'] ?? null, $params['proof'] ?? null))
			return null;
	}
	return $op;
}

function opConfirmResend($uid)
{
	View::showInfo(...opConfirmResendResult($uid));
}

function opConfirmResendResult($uid): array
{
	global $db, $_cfg, $_GS;
	$sms = $_SESSION['_confirm_sms'] ?? null;
	$op = $sms
		? $db->fetch1Row($db->select('Hist', '*', 'hID=?d and huID=?d and hOper=?', [$sms['id'], $uid, 'CONFIRM']))
		: opConfirmPendingMail((int)$uid);
	if (!$op)
		return ['*Denied'];
	$t = subStamps($op['hTS']);
	$a = strToArray($op['hParams']);
	$channel = $a['channel'] ?? '';
	if (!in_array($channel, array('email', 'sms'), true))
		$channel = $sms || !empty($a['tel']) ? 'sms' : 'email';
	if (($sms || $channel === 'sms') && (!opConfirmSmsMatches($op, $a)
		|| (!empty($_cfg['Confirm_DifIP']) && $_GS['client_ip'] != $op['hIP'])))
		return ['*Denied'];
	$redirect = moduleToLink('confirm') . ($channel === 'sms' ? '?need_confirm_sms' : '?resent');
	if (!$op['hTag'] and (($t > 1 * HS2_UNIX_MINUTE) and ($t < 10 * HS2_UNIX_MINUTE)))
	{
		$a['count'] = intval($a['count'] ?? 0) + 1;
		if ($a['count'] <= 3)
		{
			$sent = $channel === 'sms'
				? opConfirmPrepareSMS($uid, $a['oper'], $a, $a['module'], $a['tel'] ?? '')
				: opConfirmPrepare($uid, $a['oper'], $a, $a['module'], $a['mail'] ?? '');
			if ($sent)
				return ['Completed', $redirect];
		}
	}
	return ['*Error', $redirect];
}

function opConfirmTry($uid, $params)
{
	useLib($m = $params['module']);
	$f = 'op' . $params['mname'] . 'Confirm';
	if (function_exists($f))
		return $f($uid, $params);
	return false;
}

?>
