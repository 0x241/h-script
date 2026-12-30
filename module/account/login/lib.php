<?php

use HScript\Util\StringHelper;
use HScript\Security\FailedLoginPolicy;
use HScript\Security\LoginTotp;
use HScript\Security\SafeUrl;

use HScript\Template\View;

if (!function_exists('loginReturnUrl'))
{
	function loginReturnUrl($url): string
	{
		return is_string($url) ? SafeUrl::returnPath($url) : '';
	}
}

function loginDestination($url): string
{
	$route = loginReturnUrl($url);
	// fullURL() already appends a slash to the application root.
	return $route === '' ? moduleToLink('cabinet') : ltrim($route, '/');
}

/* 
	Module: account/login
*/

function opLoginPrepare($login, $pass, $gaCode = '', bool $deferGa = false): int|string|array
{
	global $db, $_cfg, $_GS;
	if (StringHelper::sEmpty($login) or StringHelper::sEmpty($pass))
		return 'login_empty';
	$candidate = $db->fetch1Row($db->select('Users LEFT JOIN AddInfo ON auID=uID',
		'uID, uLogin, uPass, aGA, aFailedLoginThreshold', 'uLogin=?', array($login)));
	if (empty($candidate['uID']))
		return 'login_not_found';

	$uid = (int)$candidate['uID'];
	$hasGa = !empty($candidate['aGA']);
	$now = time();
	if ((!$hasGa || LoginTotp::allowAttempt($db, $uid, $_GS['client_ip'], $now))
		&& verifyPasswordWithLegacyDigest($pass, $candidate['uPass'], $_cfg['Const_Salt'])
		&& $candidate['uLogin'] == $login)
	{
		if (!verifyPassword($pass, $candidate['uPass']) or passwordHashNeedsRehash($candidate['uPass']))
		{
			$candidate['uPass'] = hashPassword($pass);
			$db->update('Users', array('uPass' => $candidate['uPass']), '', 'uID=?d', array($uid));
		}
		if ($hasGa && $deferGa)
			return ['uid' => $uid, 'binding' => loginGaBinding($candidate), 'expires' => $now + 300,
				'minute' => intdiv($now, 60), 'ip' => $_GS['client_ip']];
		if (!$hasGa || LoginTotp::verifyOnce($db, $uid, $candidate['aGA'], $gaCode, time()))
			return $uid;
		return loginFailure($candidate, 'GA_wrong');
	}
	return loginFailure($candidate, 'login_not_found');
}

function loginFailure(array $candidate, string $error): string
{
	global $db, $_cfg;
	$uid = (int)$candidate['uID'];
	if (FailedLoginPolicy::effective($_cfg['Sec_BFC'], $candidate['aFailedLoginThreshold']) > 0)
		$db->update('Users', array('uBFC=' => 'LEAST(uBFC+1,2147483647)'), '', 'uID=?d', array($uid));
	return $error;
}

function loginGaBinding(array $user): string
{
	// Invalidate the password step on session rotation or a change of credentials.
	return hash('sha256', serialize([session_id(), (int)$user['uID'], $user['uLogin'], $user['uPass'], $user['aGA']]));
}

function loginClearGa(): void
{
	// Certificates from another tab must not authorize a replacement challenge.
	unset($_SESSION['_login_ga'], $_SESSION['_login_restart'], $_SESSION['_cert']['login_ga_frm'], $_SESSION['_cert']['login_cancel_frm']);
}

// Navigation after cancellation or a terminal error cannot authorize a login.
// Keep it separate from the password step, on this source only, for a fixed time.
function loginGaRestart(string $url, string $error, int $now): void
{
	global $_GS;
	loginClearGa();
	$_SESSION['_login_restart'] = [
		'url' => loginReturnUrl($url), 'error' => $error, 'expires' => $now + 300, 'ip' => $_GS['client_ip'],
	];
}

function loginGaPage(int $now, bool $restart = false): array
{
	global $_GS;
	$pending = $_SESSION['_login_ga'] ?? null;
	if (!$restart && $pending)
	{
		$sameSource = $pending['ip'] === $_GS['client_ip'];
		$url = $sameSource ? loginReturnUrl($pending['url'] ?? '') : '';
		if ($sameSource && $pending['expires'] > $now)
			return [$url, true, ''];
		loginGaRestart($url, 'ga_expired', $now);
	}

	$hint = $_SESSION['_login_restart'] ?? null;
	if (!$hint || $hint['ip'] !== $_GS['client_ip'] || $hint['expires'] <= $now)
	{
		unset($_SESSION['_login_restart']);
		return ['', false, 'ga_expired'];
	}
	return [loginReturnUrl($hint['url']), false, $hint['error']];
}

function loginFinishGa($code, int $now): int|string
{
	global $db, $_GS;
	$pending = $_SESSION['_login_ga'] ?? null;
	loginClearGa();
	if (!$pending || $pending['expires'] <= $now || $pending['ip'] !== $_GS['client_ip'])
		return 'ga_expired';

	$user = opReadUser($pending['uid']);
	if (empty($user['aGA']) || !hash_equals($pending['binding'], loginGaBinding($user)))
		return 'ga_expired';
	// The password already consumed one attempt for this account, source and minute.
	$retry = !empty($pending['retry']) || $pending['minute'] !== intdiv($now, 60);
	if ($retry && !LoginTotp::allowAttempt($db, $pending['uid'], $_GS['client_ip'], $now))
		return loginFailure($user, 'login_not_found');
	if (LoginTotp::verifyOnce($db, $pending['uid'], $user['aGA'], $code, $now))
		return $pending['uid'];

	// Only a wrong code allows another attempt, with a fresh certificate and the original deadline.
	$pending['retry'] = 'GA_wrong';
	$_SESSION['_login_ga'] = $pending;
	return loginFailure($user, 'GA_wrong');
}

function opLogin($uid, $url, $set_new_ip = false, $from_admin = false, $remember = false, $notify_admin_login = true)
{
	$usr = opReadUser($uid);
	if (!$usr['uID'])
		return 'user_not_found';
	global $_GS, $db, $_cfg, $_user;
	$impersonator = array();
	if ($from_admin)
	{
		$impersonator_id = _uid();
		if (($impersonator_id < 1) or (intval($_user['uLevel'] ?? 0) < 90))
			return 'access_denied';
		if ((int)($usr['uState'] ?? 0) !== 1)
			return 'not_active';
		if ((int)($usr['uLevel'] ?? 0) >= (int)$_user['uLevel'])
			return 'access_denied';
		$impersonator = array(
			'uID' => $impersonator_id,
			'uLogin' => (string)($_user['uLogin'] ?? '')
		);
	}
	if (!$from_admin)
	{
		if ($usr['uState'] == 0)
			return 'not_active';
		elseif ($usr['uState'] == 2)
		{
			$t = stampToTime($usr['uBTS']);
			if (time() < $t)
			{
				View::setPage('ban_date', View::timeToStr($t));
				return 'banned';
			}
			else
				$db->update('Users', array('uState' => 1, 'uBTS' => 0), 'uID=?d', array($uid));
		}
		elseif ($usr['uState'] == 3)
			return 'blocked';
		if ($_cfg['Sec_LockSite'] and ($usr['uLevel'] < 90))
			View::showInfo('*Denied', moduleToLink('account/login'));
		if (!$set_new_ip)
		{
			if (FailedLoginPolicy::needsConfirmation($_cfg['Sec_BFC'], $usr['aFailedLoginThreshold'], (int)$usr['uBFC']))
			{
				useLib('confirm');
				if (opConfirmPrepare($uid, 'BFLOGIN', array('url' => $url, 'remember' => $remember), 'account/login') === false)
					return 'login_not_found';
				$_SESSION['_login_notice'] = 'BFLOGIN';
				View::showInfo('Saved', moduleToLink('confirm') . '?brute_force');
			}
			$ip_security = isset($usr['aIPSec']) ? intval($usr['aIPSec']) : 0;
			if (($_cfg['Sec_IP'] > 0) or ($ip_security > 0))
				if (!compare_ip($usr['uLIP'], $_GS['client_ip'], max($_cfg['Sec_IP'], $ip_security)))
				{
					useLib('confirm');
					if (opConfirmPrepare($uid, 'SECLOGIN', array('url' => $url, 'remember' => $remember), 'account/login') === false)
						return 'login_not_found';
					$_SESSION['_login_notice'] = 'SECLOGIN';
					View::showInfo('Saved', moduleToLink('confirm') . '?ip_changed');
				}
		}
	}
	resetSessionSafely();
	$now = time();
	$_SESSION['_sid'] = $_cfg['sys_id'];
	$_SESSION['_remember'] = $remember;
	$_SESSION['_uid'] = $uid;
	$_SESSION['_lts'] = $now;
	$_SESSION['_lip'] = $_GS['client_ip'];
	// uLSess is varchar(32), so keep the stored format while using a
	// cryptographically secure 128-bit token instead of uniqid()/MD5.
	$_SESSION['_lsess'] = bin2hex(random_bytes(16));
	if ($impersonator)
	{
		$_SESSION['_impersonator_uid'] = $impersonator['uID'];
		$_SESSION['_impersonator_login'] = $impersonator['uLogin'];
		$_SESSION['_impersonator_started'] = $now;
	}
	// Keep a session-only recovery token even when "Remember me" is disabled.
	// If PHP rotates or temporarily loses its session cookie, auth.php can restore
	// the same standard-user login without turning it into a persistent login.
	$session_cookie = ($remember ? 'r:' : 's:') . $_SESSION['_lsess'];
	hsSetCookie('sess', $session_cookie, $remember ? time() + 30 * HS2_UNIX_DAY : 0);
	setcookie('lang', $usr['uLang'], time() + 30 * HS2_UNIX_DAY, '/');
	setcookie('mode', $usr['uMode'], time() + 30 * HS2_UNIX_DAY, '/');
	setcookie('theme', $usr['uTheme'], time() + 30 * HS2_UNIX_DAY, '/');
	if (!$from_admin)
	{
		$db->update('Users', array('uLIP' => $_SESSION['_lip'], 'uLSess' => $_SESSION['_lsess'], 'uBFC' => 0), '', 'uID=?d', array($uid));
		opAddHist('LOGIN', $uid);
		if (($usr['uLevel'] >= 90) and $notify_admin_login)
			View::SendMailToAdmin(
				'AdminIn', 
				opUserConsts($usr)
			);
	}
	View::showInfo('LogIn', loginDestination($url));
}

function opLoginOut($text)
{
	if ($uid = _uid())
	{
		hsSetCookie('sess', '', time() - HS2_UNIX_DAY);
		global $db;
		$db->update('Users', array('uLTS' => 0), '', 'uID=?d', array($uid));
		opAddHist('LOGOUT', $uid, $text);
	}
	resetSessionSafely();
}

function opLoginConfirm($uid, $params)
{
	return opLogin($uid, $params['url'], true, false, $params['remember']);
}

?>
