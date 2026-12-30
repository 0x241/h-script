<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Database\Connection;
use HScript\Queue\JobQueue;
use HScript\Template\View;

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/module/confirm/lib.php';

function confirmationCodeAssert(bool $condition, string $message): void
{
	if (!$condition)
		throw new RuntimeException($message);
}

$_cfg = array(
	'sys_id' => 'confirmation-test-system',
	'Const_Salt' => 'confirmation-test-salt',
);

$memo = opConfirmCodeMemo('482913');
confirmationCodeAssert((bool) preg_match('/^[a-f0-9]{32}$/', $memo), 'Stored confirmation code is not a 32-character HMAC');
confirmationCodeAssert($memo === opConfirmCodeMemo('482913'), 'Confirmation code HMAC is not deterministic');
confirmationCodeAssert($memo !== opConfirmCodeMemo('482914'), 'Different confirmation codes produced the same HMAC');
$longCode = '0f59118c2b06d9852dfa04bd7a0a84ae';
$longMemo = opConfirmCodeMemo($longCode);
confirmationCodeAssert((bool) preg_match('/^[a-f0-9]{32}$/', $longMemo), 'Long confirmation code HMAC has the wrong format');
confirmationCodeAssert($longMemo !== $longCode, 'Long confirmation code is stored in plaintext');

$db = new class {
	public array $calls = array();

	public function count($table, $filter = '', $values = null, $field = ''): int
	{
		$this->calls[] = array($table, $filter, $values, $field);
		return count($this->calls) === 1 ? 1 : 0;
	}
};

$code = opConfirmGenerateCode();
confirmationCodeAssert((bool) preg_match('/^[a-f0-9]{32}$/', $code), 'Email confirmation code is not exactly 32 hexadecimal characters');
confirmationCodeAssert(count($db->calls) === 2, 'Confirmation code collision was not retried');
confirmationCodeAssert($db->calls[0][0] === 'Hist', 'Confirmation code checked the wrong table');
confirmationCodeAssert($db->calls[0][1] === 'hOper=? and (hMemo=? or hMemo=?)', 'Confirmation code did not check historical code collisions');
confirmationCodeAssert($db->calls[0][2][0] === 'CONFIRM', 'Confirmation code checked the wrong operation');
confirmationCodeAssert(
	(bool) preg_match('/^[a-f0-9]{32}$/', $db->calls[0][2][1]),
	'Confirmation code collision check did not use the stored HMAC'
);
confirmationCodeAssert(
	(bool) preg_match('/^[a-f0-9]{32}$/', $db->calls[0][2][2]),
	'Confirmation code collision check did not protect legacy plaintext codes'
);

$smsCode = opConfirmGenerateCode(6);
confirmationCodeAssert((bool) preg_match('/^[0-9]{6}$/', $smsCode), 'SMS confirmation code is not exactly 6 digits');

$db = new class {
	public int $calls = 0;

	public function count($table, $filter = '', $values = null, $field = ''): int
	{
		$this->calls++;
		return 1;
	}
};

$failedSafely = false;
try
{
	opConfirmGenerateCode();
}
catch (RuntimeException $e)
{
	$failedSafely = $e->getMessage() === 'Unable to generate a unique confirmation code';
}
confirmationCodeAssert($failedSafely, 'Confirmation code generator did not fail safely after repeated collisions');
confirmationCodeAssert($db->calls === 20, 'Confirmation code generator used an unexpected retry limit');

$template = file_get_contents(dirname(__DIR__) . '/tpl/confirm/index.twig');
confirmationCodeAssert(
	str_contains($template, "code_mode == 'long'")
		&& str_contains($template, "isset_IN('Code')")
		&& str_contains($template, 'name="Code"')
		&& str_contains($template, 'maxlength="60"')
		&& !str_contains($template, 'name="Code" value="{{ code_value }}" type="hidden"'),
	'Legacy long confirmation links do not use the visible full-length field'
);
confirmationCodeAssert(
	str_contains($template, "_SESSION._confirm_code_mode")
		&& str_contains($template, "{% set code_mode = 'long' %}")
		&& str_contains($template, "_IN('CodeMode')")
		&& str_contains($template, 'name="CodeMode" value="{{ code_mode }}"')
		&& !str_contains($template, "'confirm.choose_format'")
		&& !str_contains($template, '?mode=short'),
	'Direct confirmation visits do not use a universal full-length field'
);
$controller = file_get_contents(dirname(__DIR__) . '/module/confirm/index.php');
confirmationCodeAssert(
	str_contains($controller, '$memo !== $code') && str_contains($controller, "array('CONFIRM', \$code)"),
	'Legacy plaintext 32-character confirmation codes no longer have a lookup fallback'
);
confirmationCodeAssert(
	str_contains($controller, "unset(\$_SESSION['_confirm_code_mode'])"),
	'Confirmation channel hint is not cleared after a successful operation'
);
$library = file_get_contents(dirname(__DIR__) . '/module/confirm/lib.php');
confirmationCodeAssert(
	str_contains($library, "\$_SESSION['_confirm_code_mode'] = 'long'")
		&& str_contains($library, "\$_SESSION['_confirm_code_mode'] = 'short'"),
	'Confirmation preparation does not remember whether e-mail or SMS was used'
);
confirmationCodeAssert(
	str_contains($library, "\$params['channel'] = 'email'")
		&& str_contains($library, "\$params['channel'] = 'sms'")
		&& str_contains($library, 'function opConfirmResend(')
		&& str_contains($library, "\$channel === 'sms'")
		&& !str_contains($library, 'function opConfirmResendSMS('),
	'Resending a confirmation no longer preserves its original delivery channel'
);

// Exercise the actual mail and SMS queues, keeping all writes in memory.
chdir(dirname(__DIR__));
require 'module/lib.php';
require 'module/account/login/lib.php';
require 'module/sms/lib.php';

function useLib($module): void {}
function _uid(): int { return 0; }
function moduleToLink($module, $chpu = false, $https = 0): string
{
	confirmationCodeAssert($module === 'confirm', 'Unexpected redirect during login');
	return 'confirm';
}

$db = new class extends Connection {
	public array $user = [
		'uID' => 7, 'uState' => 1, 'uLevel' => 1, 'uLogin' => 'fixture', 'aName' => 'Fixture',
		'uMail' => 'fixture@example.test', 'aTel' => '12025550123', 'uLang' => 'en',
		'uBFC' => 3, 'aFailedLoginThreshold' => null, 'uLIP' => '192.0.2.1',
	];
	public array $rows = [];
	public int $checks = 0;

	public function select($table, $fields = '*', $filter = '', $ph_values = null, $order = '', $limit = '', $group = '')
	{
		confirmationCodeAssert(str_starts_with($table, 'Users') && $ph_values === [7], 'Unexpected user lookup');
		return $this->user;
	}
	public function fetch1Row($qr) { return $qr; }
	public function count($table, $filter = '', $ph_values = null, $field = '')
	{
		$this->checks++;
		return 0;
	}
	public function insert($table, $fields_and_values, $fields = '', $as_replace = false)
	{
		$this->rows[$table][] = $fields_and_values;
		return count($this->rows[$table]);
	}
};
$jobQueue = new JobQueue($db);
$_cfg += ['Sys_NotifyMail' => 'notify@example.test', 'Sec_LockSite' => 0, 'Sec_IP' => 4,
	'Sec_BFC' => 3, 'Telemetry_Domain' => 'installed.test'];
$_GS['module'] = 'account/login';
$_GS['client_ip'] = '192.0.2.2';
$_GS['root_dir'] = 'app/';
$_GS['https'] = false;
$_SESSION = [];
putenv('APP_ENV=production');
putenv('APP_DOMAIN=Login.Example.test');
$_SERVER = ['REQUEST_METHOD' => 'POST', 'SERVER_NAME' => 'login.example.test',
	'HTTP_HOST' => 'unknown.test', 'HTTP_X_FORWARDED_HOST' => 'login.example.test'];

foreach ([3, 0] as $threshold)
{
	$_cfg['Sec_BFC'] = $threshold;
	confirmationCodeAssert(opLogin(7, 'cabinet') === 'login_not_found', 'Required login confirmation was skipped');
}
confirmationCodeAssert(opLogin(7, '', false, true) === 'access_denied', 'Guest impersonation allowed');
foreach (['login.example.test:65536', 'login.example.test:0', 'login.example.test.other.test', 'login.example.test/'] as $host)
{
	$_SERVER['HTTP_HOST'] = $host;
	confirmationCodeAssert(opConfirmPrepare(7, 'BFLOGIN') === false, 'Invalid Host accepted');
}
unset($_SERVER['HTTP_HOST']);
confirmationCodeAssert(opConfirmPrepare(7, 'BFLOGIN') === false, 'Missing HTTP Host accepted');
$_SERVER['HTTP_HOST'] = 'installed.test';
foreach (['https://installed.test', 'installed.test/path', 'bad..test', 'user@installed.test'] as $invalid)
{
	putenv('APP_DOMAIN=' . $invalid);
	confirmationCodeAssert(opConfirmPrepare(7, 'SECLOGIN') === false, 'Invalid APP_DOMAIN used or silently replaced');
}
putenv('APP_DOMAIN');
unset($_cfg['Telemetry_Domain']);
confirmationCodeAssert(opConfirmPrepare(7, 'BFLOGIN') === false, 'Request supplied the trusted domain');
confirmationCodeAssert(!$db->checks && !$db->rows && !$_SESSION, 'Rejected confirmation changed history, queue or session');

$_cfg['Telemetry_Domain'] = 'installed.test';
confirmationCodeAssert(opConfirmUrl() === null, 'Telemetry cannot supply a trusted origin');
putenv('APP_DOMAIN=Login.Example.test');
unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_METHOD']);
confirmationCodeAssert(opConfirmUrl() === 'https://login.example.test/app/confirm', 'CLI lost the configured origin');
$_GS['root_dir'] = '~shared/my site/';
confirmationCodeAssert(opConfirmUrl() === 'https://login.example.test/~shared/my%20site/confirm', 'Shared hosting path changed');
$_GS['root_dir'] = 'app/';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'LOGIN.example.test:443';
$_SERVER['HTTP_X_FORWARDED_HOST'] = $_GS['domain'] = 'other.test';
$_GS['root_url'] = 'http://other.test/';
// xSysStop terminates a rejected form with exit(0). Require both real guards to return.
$formsChecked = false;
register_shutdown_function(static function () use (&$formsChecked): void {
	if (!$formsChecked) exit(1);
});
foreach (['ru' => 'BFLOGIN', 'en' => 'SECLOGIN'] as $lang => $operation)
{
	$db->user['uLang'] = $lang;
	View::getFormCert('login_frm');
	$_IN = $_POST = ['__Cert' => $cert = $_SESSION['_cert']['login_frm'][0]];
	View::checkFormSecurity('login_frm');
	confirmationCodeAssert(!View::chkFormCert($cert, 'login_frm'), 'Login certificate was reusable');
	confirmationCodeAssert(opConfirmPrepare(7, $operation, ['url' => 'cabinet', 'remember' => true]), 'Mail was not queued');
	$job = end($db->rows['Jobs']);
	$mail = json_decode($job['jPayload'], true, 512, JSON_THROW_ON_ERROR);
	$history = end($db->rows['Hist']);
	$params = strToArray($history['hParams']);
	confirmationCodeAssert($job['jType'] === 'email' && $_SESSION['_confirm_code_mode'] === 'long'
		&& $mail['subject'] === View::translationReadBundledFile($lang)['mail.user.' . strtolower('AskConfirm' . $operation) . '.subject']
		&& preg_match('~href="https://login\.example\.test/app/confirm\?code=([a-f0-9]{32})"~', $mail['message'], $match)
		&& !str_contains($mail['message'], 'other.test'), 'Incorrect confirmation email in ' . $lang);
	confirmationCodeAssert($history['hMemo'] === opConfirmCodeMemo($match[1]) && $params['oper'] === $operation
		&& $params['channel'] === 'email' && $params['url'] === 'cabinet' && $params['remember'], 'Login history changed');
}

foreach (['BFLOGIN'=>'login', 'SECLOGIN'=>'login', 'REG'=>'register', 'RSTPASS'=>'recovery'] as $operation => $back) {
	$_SESSION = [];
	confirmationCodeAssert(opConfirmPrepare(7, $operation) && $_SESSION['_confirm_back'] === $back
		&& !isset($_SESSION['nuid']) && !isset($_SESSION['_confirm_sms']), 'Guest email navigation changed permissions');
}
putenv('APP_ENV=local');
putenv('APP_DOMAIN=hs.local');
putenv('APP_PORT');
putenv('APP_HTTPS');
$_SERVER['HTTP_HOST'] = 'hs.local';
$_GS['root_dir'] = '';
confirmationCodeAssert(opConfirmUrl() === 'http://hs.local/confirm', 'Local HTTP origin changed');
$_SERVER['HTTP_HOST'] = 'hs.local:8080';
confirmationCodeAssert(opConfirmUrl() === 'http://hs.local:8080/confirm', 'Docker port lost');
$_SERVER['HTTP_HOST'] = 'hs.local:9000';
confirmationCodeAssert(opConfirmUrl() === 'http://hs.local/confirm', 'Unconfigured port copied from request');
$_cfg['Sec_HTTPSMode'] = 1;
confirmationCodeAssert(opConfirmUrl() === 'https://hs.local/confirm', 'Forced HTTPS ignored');
putenv('APP_DOMAIN');
confirmationCodeAssert((bool)opConfirmPrepareSMS(7, 'REG', [], 'account/register'), 'SMS was not queued');
confirmationCodeAssert(!isset($_SESSION['_confirm_back']), 'SMS inherited a guest email destination');
$job = end($db->rows['Jobs']);
$sms = json_decode($job['jPayload'], true, 512, JSON_THROW_ON_ERROR);
$history = end($db->rows['Hist']);
confirmationCodeAssert($job['jType'] === 'sms' && $_SESSION['_confirm_code_mode'] === 'short'
	&& preg_match('/^Code: ([0-9]{6})$/D', $sms['text'], $match)
	&& $history['hMemo'] === opConfirmCodeMemo($match[1]) && strToArray($history['hParams'])['channel'] === 'sms',
	'SMS format or stored confirmation changed');

$formsChecked = true;
echo "Confirmation code tests passed.\n";
