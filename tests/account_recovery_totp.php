<?php

declare(strict_types=1);

use HScript\Database\Connection;
use HScript\Queue\JobQueue;
use HScript\Template\View;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
require 'module/lib.php';
require 'module/confirm/lib.php';
require 'module/account/change_mail/lib.php';
require 'module/account/reset_pass/lib.php';
require 'module/account/login/lib.php';
require 'tests/fixtures/login_ga.php';

function _uid(): int { return (int)($_SESSION['_uid'] ?? 0); }
function useLib($module): void {}
function moduleToLink($module = ''): string { return $module; }
function recoveryCheck(bool $ok, string $message): void
{
	if (!$ok) throw new RuntimeException($message);
}

final class RecoveryDb extends Connection
{
	public array $user;
	public array $rows = [];
	public array $limits = [];
	private int $affected = 0;

	public function select($table, $fields = '*', $filter = '', $params = null, $order = '', $limit = '', $group = '')
	{
		if ($table === 'Hist')
			return end($this->rows['Hist']);
		$key = $filter === 'uLogin=?' ? 'uLogin' : 'uID';
		return $this->user[$key] === $params[0] ? $this->user : null;
	}
	public function fetch1Row($query) { return $query; }
	public function count($table, $filter = '', $params = null, $field = '') { return 0; }
	public function insert($table, $values, $fields = '', $replace = false)
	{
		$this->rows[$table][] = $values;
		return count($this->rows[$table]);
	}
	public function update($table, $values, $fields = '', $filter = '', $params = null)
	{
		if ($table === 'Hist') {
			$row = &$this->rows['Hist'][0];
			recoveryCheck($filter === 'hID=?d AND huID=?d AND hOper=? AND hTag=0'
				&& $params === [1, $row['huID'], 'CONFIRM'] && $values === ['hTag' => 1], 'Unexpected confirmation write');
			if ($row['hTag']) return 0;
			$row['hTag'] = 1;
			return 1;
		}
		recoveryCheck($table === 'Users' && $params === [$this->user['uID']], 'Unexpected account write');
		$this->user = array_replace($this->user, $values);
		return 1;
	}
	public function query($query, $params = null)
	{
		[$key, $minute, , $limit] = $params;
		$count = $this->limits[$key][$minute] ?? 0;
		$this->limits[$key][$minute] = min($limit, $count + 1);
		$this->affected = (int)($count < $limit);
		return 0;
	}
	public function affCount() { return $this->affected; }
	public function delete($table, $filter = '', $params = null, $order = '', $limit = '') { return 0; }

	public function lastMail(): array
	{
		return JobQueue::decodePayload(end($this->rows['Jobs'])['jPayload']);
	}
}

putenv('APP_DOMAIN=fixture.invalid');
$_SERVER['HTTP_HOST'] = 'fixture.invalid';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GS['module'] = 'account/change_mail';
$_GS['client_ip'] = '192.0.2.7';
$_cfg = ['UI__Langs' => ['ru', 'en'], 'Const_Salt' => 'fixture', 'Sec_BFC' => 0,
	'sys_id' => 'fixture', 'Sec_LockSite' => 0, 'Sec_IP' => 0, 'Sys_AdminMail' => 'admin@fixture.invalid',
	'Sys_NotifyMail' => 'notify@fixture.invalid', 'Account_ChangeMailCaptcha' => 0];
View::initialize();
$twig = (new ReflectionProperty(View::class, 'environment'))->getValue();
$twig->setCache(false);
$ga = new GoogleAuthenticator();
$password = 'fixture-password';
$hash = hashPassword($password);
$new = 'new@fixture.invalid';

// Both a rejected CSRF check and a successful login redirect terminate with exit(0).
$expectedLogin = null;
register_shutdown_function(static function () use (&$expectedLogin): void {
	global $db;
	if (!$expectedLogin || _uid() !== $expectedLogin || empty($_SESSION['_lsess'])
		|| opReadUser($expectedLogin)['uLSess'] !== $_SESSION['_lsess']
		|| end($db->rows['Hist'])['hOper'] !== 'LOGIN')
		exit(1);
	echo "Account recovery TOTP checks passed.\n";
});
foreach ([1 => 'ru', 99 => 'en'] as $level => $lang)
foreach ([false, true] as $protected)
{
	$db = new RecoveryDb();
	$jobQueue = new JobQueue($db);
	$uid = $level === 1 ? 7 : 1;
	$secret = $protected ? $ga->generateSecret() : null;
	$old = 'old@fixture.invalid';
	$_cfg['Const_NoLogins'] = $level === 99;
	$_cfg['Account_ChangeMailConfirm'] = ($level === 99) === $protected;
	$_GS['lang'] = $lang;
	$_user = $db->user = ['uID' => $uid, 'uState' => 1, 'uLevel' => $level, 'uLang' => $lang,
		'uLogin' => $_cfg['Const_NoLogins'] ? $old : 'fixture', 'uMail' => $old, 'aName' => 'Fixture',
		'uMode' => '', 'uTheme' => '', 'uPass' => $hash, 'aGA' => $secret, 'aFailedLoginThreshold' => null, 'uBFC' => 0];
	$_SESSION = ['_uid' => $uid, '_lsess' => bin2hex(random_bytes(16))];
	$_IN = ['Pass' => $password, 'GA' => '123456'];
	if ($protected) View::setError('GA_wrong', '', false);
	$html = $twig->render('account/change_mail/index.twig', ['_cfg' => $_cfg, 'user' => $_user,
		'current_lang' => $lang, 'tpl_module' => $_GS['module'], '_GET' => []]);
	$text = View::translationReadBundledFile($lang);
	recoveryCheck(str_contains($html, 'name="GA"') === $protected && !str_contains($html, 'name="Login"')
		&& !str_contains($html, $password) && !str_contains($html, 'value="123456"'), "Mail form $lang");
	if ($protected)
		recoveryCheck(str_contains($html, $text['auth.field.ga_code']) && str_contains($html, $text['auth.error.ga_wrong'])
			&& !str_contains($html, $secret), "Localized second factor $lang");
	recoveryCheck((bool)preg_match('/name="__Cert" value="([a-f0-9]{64})"/', $html, $match), 'Missing certificate');
	$_POST = [];
	recoveryCheck(!View::consumeFormCertificate(), 'Missing CSRF accepted');
	$_POST = $_IN = ['__Cert' => $match[1]];
	View::checkFormSecurity();
	recoveryCheck(!View::consumeFormCertificate(), 'Replayed CSRF accepted');

	$session = $_SESSION;
	$_SESSION = [];
	recoveryCheck(opChangeMailPrepare($new, $password) === false, 'Guest allowed');
	$_SESSION = ['_uid' => $uid + 1] + $session;
	recoveryCheck(opChangeMailPrepare($new, $password) === false, 'Different account allowed');
	$_SESSION = $session;
	recoveryCheck(opChangeMailPrepare($new, 'wrong', $protected ? $ga->getCode($secret) : '') === 'pass_not_found',
		'Incorrect password accepted');
	recoveryCheck(!opChangeMail($uid, $new) && opChangeMailConfirm($uid, ['mail' => $new]) === 'oper_wrong',
		'Unverified or legacy mail change accepted');
	if ($protected)
		foreach (['', loginFixtureWrongCode($ga, $secret), ['123456'], $ga->getCode($secret) . ' '] as $bad)
			recoveryCheck(opChangeMailPrepare($new, $password, $bad) === 'GA_wrong', 'Invalid factor accepted');
	recoveryCheck(!$db->rows && opReadUser($uid)['uMail'] === $old, 'Rejected request had side effects');

	$code = $protected ? $ga->getCode($secret) : '';
	recoveryCheck(opChangeMailPrepare($new, $password, $code) === true, 'Valid mail request rejected');
	if ($protected)
		recoveryCheck(opChangeMailPrepare($new, $password, $code) === 'GA_wrong', 'Reused code accepted');
	if ($_cfg['Account_ChangeMailConfirm'])
	{
		$op = ['hID' => 1] + $db->rows['Hist'][0];
		$params = strToArray($op['hParams']);
		recoveryCheck($params['oper'] === 'CHGMAIL' && $db->lastMail()['to'] === $new
			&& opReadUser($uid)['uMail'] === $old, 'Email changed before confirmation');
		unset($_SESSION['_confirm_code_mode']);
		recoveryCheck(opConfirmPendingMail($uid) !== null, 'Current mail proof lost without display hint');
		$_SESSION = [];
		recoveryCheck(opChangeMailClaim($op, $params) === 'oper_wrong' && $db->rows['Hist'][0]['hTag'] === 0,
			'Guest consumed the mail confirmation');
		$_SESSION = ['_lsess' => bin2hex(random_bytes(16))] + $session;
		recoveryCheck(opConfirmPendingMail($uid, $invalidContext) === null && $invalidContext === 'change_mail'
			&& opConfirmResendResult($uid) === ['*Denied'], 'Mail resend outlived its authenticated session');
		recoveryCheck(opChangeMailClaim($op, $params) === 'oper_wrong' && $db->rows['Hist'][0]['hTag'] === 0,
			'Different session consumed the mail confirmation');
		recoveryCheck(opConfirmTry($uid, $params) === 'oper_wrong', 'Different session accepted');
		$_SESSION = $session;
		recoveryCheck(opConfirmTry($uid, ['mail' => $old] + $params) === 'oper_wrong', 'Different destination accepted');
		$db->user['aGA'] = $ga->generateSecret();
		recoveryCheck(opChangeMailClaim($op, $params) === 'oper_wrong' && $db->rows['Hist'][0]['hTag'] === 0,
			'Invalid proof consumed the mail confirmation');
		$db->user['aGA'] = $secret;
		recoveryCheck(opChangeMailClaim($op, $params) === true && $db->rows['Hist'][0]['hTag'] === 1
			&& opChangeMailClaim($op, $params) === 'code_used', 'Original session did not claim exactly once');
		$db->user['aGA'] = $ga->generateSecret();
		recoveryCheck(opConfirmTry($uid, $params) === 'oper_wrong', 'Changed factor ignored after claim');
		$db->user['aGA'] = $secret;
		recoveryCheck(opChangeMail($uid, $params['mail'], $params['proof']), 'Confirmed mail change failed');
	}
	$saved = opReadUser($uid);
	$login = $_cfg['Const_NoLogins'] ? $new : 'fixture';
	recoveryCheck($saved['uMail'] === $new && $saved['uLogin'] === $login && $saved['aGA'] === $secret, 'Mail persistence');

	$_SESSION = [];
	recoveryCheck(opResetPass($uid), 'Password recovery failed');
	$saved = opReadUser($uid);
	$mail = $db->lastMail();
	recoveryCheck($saved['aGA'] === $secret && $saved['uPTS'] === 1 && $mail['to'] === $new
		&& preg_match('/\b[0-9]{8}\b/', $mail['message'], $match) && verifyPassword($match[0], $saved['uPass'])
		&& !verifyPassword($password, $saved['uPass']), 'Reset state or delivery incorrect');
	if ($protected)
	{
		recoveryCheck(opLoginPrepare($login, $match[0]) === 'GA_wrong', 'Password alone accepted after reset');
		recoveryCheck(opLoginPrepare($login, $match[0], loginFixtureWrongCode($ga, $secret)) === 'GA_wrong', 'Invalid login code accepted');
	}
	$fresh = $protected ? $ga->getCode($secret, intdiv(time(), 30) + 1) : '';
	$authenticated = opLoginPrepare($login, $match[0], $fresh);
	recoveryCheck($authenticated === $uid, 'Valid login rejected after reset');
	recoveryCheck((bool)$db->limits === $protected, 'Incorrect use of TOTP limits');
}
$expectedLogin = $uid;
opLogin($authenticated, '');
throw new RuntimeException('Login did not redirect');
