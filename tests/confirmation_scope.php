<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Database\Connection;
use HScript\Queue\JobQueue;
use HScript\Template\View;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
require 'module/lib.php';
require 'module/confirm/lib.php';
require 'module/sms/lib.php';
require 'module/account/register/lib.php';

function useLib($module): void {}
function _uid(): int { return $_SESSION['_uid'] ?? 0; }
function moduleToLink($module, $chpu = false, $https = 0): string { return $module; }
function checkConfirmation(bool $ok, string $case): void
{
	if (!$ok) throw new RuntimeException($case);
}

// Only the SQL dialect differs. Never open an application database or run jobs.
final class ConfirmationDatabase extends Connection
{
	public function __construct()
	{
		$this->link = new PDO('sqlite::memory:');
		(new ReflectionProperty(Connection::class, 'pdo'))->setValue($this, $this->link);
	}
	public function _numericFields($table) { return []; }
	public function query($query, $ph_values = null)
	{
		if (str_contains($query, 'FOR UPDATE'))
			checkConfirmation($this->link->inTransaction(), 'Lock outside transaction');
		return parent::query(str_replace(' FOR UPDATE', '', $query), $ph_values);
	}
}

$db = new ConfirmationDatabase();
$pdo = $db->link;
$pdo->exec("
	CREATE TABLE Hist (hID INTEGER PRIMARY KEY, hTS INTEGER, hOper TEXT, huID INTEGER, hIP TEXT,
		hcID INTEGER, hSum INTEGER, hoID INTEGER, hParams TEXT, hTag INTEGER DEFAULT 0, hMemo TEXT);
	CREATE TABLE Users (uID INTEGER PRIMARY KEY, uState INTEGER, uPIN TEXT, uMail TEXT, uLogin TEXT, uLang TEXT);
	CREATE TABLE AddInfo (auID INTEGER PRIMARY KEY, aTel TEXT, aName TEXT);
	CREATE TABLE Opers (oID INTEGER PRIMARY KEY, ouID INTEGER, oOper TEXT, ocID INTEGER, oState INTEGER);
	CREATE TABLE Jobs (jID INTEGER PRIMARY KEY, jPayload TEXT, jType TEXT, jState INTEGER,
		jAttempts INTEGER, jMaxAttempts INTEGER, jCTS INTEGER, jPTS INTEGER, jDTS INTEGER, jError TEXT);
	INSERT INTO Users VALUES (7,0,'','seven@example.test','seven','ru'),(8,1,'','eight@example.test','eight','en');
	INSERT INTO AddInfo VALUES (7,'12025550107','Seven'),(8,'12025550108','Eight');
	INSERT INTO Opers VALUES (41,7,'CASHOUT',2,0),(42,7,'EX',1,1),(43,8,'CASHOUT',2,0),(44,7,'EX',2,0);
");
$jobQueue = new JobQueue($db);
$_onload = $_SESSION = [];
$_cfg = ['sys_id' => 'fixture', 'Const_Salt' => 'fixture', 'Confirm_Expire' => 0, 'Confirm_DifIP' => 0,
	'Sec_MinPIN' => 4, 'Sys_NotifyMail' => 'notify@example.test', 'Account_RegLogin' => 0];
$_GS = ['client_ip' => '192.0.2.7', 'module' => 'confirm', 'root_dir' => '', 'https' => true];
$_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'fixture.test'];
putenv('APP_DOMAIN=fixture.test');

function confirmationRow(int $id): array
{
	global $db;
	return $db->fetch1Row($db->select('Hist', '*', 'hID=?d', [$id]));
}

function issueSms(int $uid, int $oid = 0): array
{
	global $db;
	$job = $oid ? opConfirmPrepareSMS($uid, 'OPER', ['oid' => $oid], 'balance/oper')
		: opConfirmPrepareSMS($uid, 'REG', [], 'account/register');
	checkConfirmation((bool)$job, 'SMS not queued');
	$payload = json_decode($db->fetch1($db->select('Jobs', 'jPayload', 'jID=?d', [$job])), true, 512, JSON_THROW_ON_ERROR);
	$id = $_SESSION['_confirm_sms']['id'];
	checkConfirmation(preg_match('/^Code: ([0-9]{6})$/D', $payload['text'], $match) === 1
		&& confirmationRow($id)['hMemo'] === opConfirmCodeMemo($match[1]), 'Queued and stored code mismatch');
	return [$id, $match[1]];
}

foreach (['ru','en'] as $lang) {
	$_GS['lang'] = $lang;
	$text = View::translationReadBundledFile($lang);
	foreach (['code_used','code_expired','code_not_found','different_ip','operation_wrong'] as $key)
		checkConfirmation(!empty($text['confirm.error.' . $key]), 'Missing confirmation error in ' . $lang);
	foreach (['confirm_frm','resend'] as $form) {
		View::getFormCert($form);
		$_POST = $_IN = ['__Cert' => $_SESSION['_cert'][$form][0]];
		checkConfirmation(View::consumeFormCertificate($form) && !View::consumeFormCertificate($form), 'Single-use form certificate');
	}
}

// A failed queue insert leaves a retry-only registration bound to this guest.
$jobQueue = null;
checkConfirmation(opConfirmPrepareSMS(7, 'REG', [], 'account/register') === false, 'Unavailable queue accepted');
$failed = $_SESSION['_confirm_sms']['id'];
$guest = $_SESSION;
checkConfirmation(opRegisterConfirmCode($failed, '000000') === 'code_not_found'
	&& strToArray(confirmationRow($failed)['hParams'])['attempts'] === 0, 'Unsent code usable');
$jobQueue = new JobQueue($db);
checkConfirmation(opConfirmResendResult(7)[0] === '*Error', 'SMS cooldown skipped');
$pdo->exec("UPDATE Hist SET hTS=" . timeToStamp(time() - 601) . " WHERE hID=$failed");
checkConfirmation(opConfirmResendResult(7)[0] === '*Error', 'Expired registration retried');
$pdo->exec("UPDATE Hist SET hTS=" . timeToStamp(time() - 75) . " WHERE hID=$failed");
$_SESSION = ['nuid' => 7];
checkConfirmation(opConfirmResendResult(7)[0] === '*Denied', 'Foreign guest retried registration');
$_SESSION = $guest;
for ($count = 1; $count <= 3; $count++) {
	checkConfirmation(opConfirmResendResult(7) === ['Completed', 'confirm?need_confirm_sms'], 'SMS retry failed');
	$id = $_SESSION['_confirm_sms']['id'];
	$row = confirmationRow($id);
	$params = strToArray($row['hParams']);
	checkConfirmation($id !== $failed && $params['count'] === $count && $params['attempts'] === 0
		&& $params['channel'] === 'sms' && $params['oper'] === 'REG', 'SMS retry changed scope');
	$pdo->exec("UPDATE Hist SET hTS=" . timeToStamp(time() - 75) . " WHERE hID=$id");
}
checkConfirmation(opConfirmResendResult(7)[0] === '*Error'
	&& (int)$pdo->query('SELECT COUNT(*) FROM Jobs')->fetchColumn() === 3, 'SMS retry limit exceeded');
$payload = json_decode($pdo->query("SELECT jPayload FROM Jobs WHERE jType='sms' ORDER BY jID DESC LIMIT 1")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
checkConfirmation($payload['to'] === '12025550107' && preg_match('/^Code: ([0-9]{6})$/D', $payload['text'], $match) === 1
	&& opConfirmCheckSms($row, $params, $match[1]) === true, 'Retried code unavailable to original guest');
$code = $match[1];
$guest = $_SESSION;
$_SESSION = ['nuid' => 7, '_confirm_code_mode' => 'short'];
checkConfirmation(opRegisterConfirmCode($id, $code) === 'code_not_found', 'Foreign guest session');
$_SESSION = $guest;
checkConfirmation(opRegisterConfirmCode($id) === 'code_not_found', 'SMS accepted by id only');
checkConfirmation(opRegisterConfirmCode($id, confirmationRow($id)['hMemo']) === 'code_not_found', 'SMS digest accepted as a code');
checkConfirmation(opRegisterConfirmCode($id, '000000') === 'code_not_found'
	&& strToArray(confirmationRow($id)['hParams'])['attempts'] === 1, 'Registration attempt rolled back');
$pdo->exec("UPDATE Hist SET hTS=" . timeToStamp(time() - 601) . " WHERE hID=$id");
checkConfirmation(opRegisterConfirmCode($id, $code) === 'code_expired', 'Unbounded registration lifetime');
[$id, $code] = issueSms(7);
checkConfirmation(opRegisterConfirmCode($id, $code) === true && (int)confirmationRow($id)['hTag'] === 1
	&& (int)$pdo->query('SELECT uState FROM Users WHERE uID=7')->fetchColumn() === 1, 'Activation not persisted');
checkConfirmation(opRegisterConfirmCode($id, $code) === 'code_used', 'Registration replay');

// The internal registration path also accepts pre-channel email records.
$mailParams = ['oper'=>'REG', 'module'=>'account/register', 'mname'=>'register', 'mail'=>'seven@example.test'];
$legacyId = opAddHist('CONFIRM', 7, $mailParams, bin2hex(random_bytes(16)));
$_SESSION = [];
checkConfirmation(opRegisterConfirmCode($legacyId) === true && opRegisterConfirmCode($legacyId) === 'code_used', 'Legacy mail registration');

$_SESSION = ['_uid' => 7];
[$id, $code] = issueSms(7, 41);
$owner = $_SESSION;
$_SESSION['_uid'] = 8;
checkConfirmation(opConfirmConsumeOperation($code) === 'code_not_found', 'Foreign authenticated user');
unset($_SESSION['_uid']);
checkConfirmation(opConfirmConsumeOperation($code) === 'code_not_found', 'Anonymous withdrawal');
$_SESSION = $owner;
$_SESSION['_confirm_sms']['oid'] = 42;
checkConfirmation(opConfirmConsumeOperation($code) === 'code_not_found', 'Operation substitution');
$_SESSION = ['_uid' => 8];
[$otherId, $otherCode] = issueSms(8, 43);
for ($i = 0; $i < 5; $i++)
	checkConfirmation(opConfirmConsumeOperation($code) === 'code_not_found', 'Foreign code accepted');
checkConfirmation(opConfirmConsumeOperation($otherCode) === 'code_used'
	&& strToArray(confirmationRow($otherId)['hParams'])['attempts'] === 5
	&& strToArray(confirmationRow($id)['hParams'])['attempts'] === 0, 'Attempt limit crossed accounts');

$_SESSION = $owner;
$_cfg['Confirm_DifIP'] = 1;
$_GS['client_ip'] = '192.0.2.8';
checkConfirmation(opConfirmConsumeOperation($code) === 'dif_ip', 'IP check lost');
$_GS['client_ip'] = '192.0.2.7';
checkConfirmation(opConfirmConsumeOperation($code)['oid'] === 41 && (int)confirmationRow($id)['hTag'] === 1, 'Withdrawal claim');
checkConfirmation(opConfirmConsumeOperation($code) === 'code_used', 'Withdrawal replay');
[$id, $code] = issueSms(7, 42);
$_cfg['Confirm_Expire'] = 1;
$pdo->exec("UPDATE Hist SET hTS=" . timeToStamp(time() - 61) . " WHERE hID=$id");
checkConfirmation(opConfirmConsumeOperation($code) === 'code_expired', 'Shorter expiry ignored');
$_cfg['Confirm_Expire'] = 0;
[$oldId, $oldCode] = issueSms(7, 41);
[$id, $code] = issueSms(7, 42);
checkConfirmation(opConfirmConsumeOperation($oldCode) === 'code_not_found' && !(int)confirmationRow($oldId)['hTag'], 'Code for another withdrawal');
checkConfirmation(opConfirmConsumeOperation($code)['oid'] === 42, 'Internal-currency withdrawal');
foreach ([43,44] as $oid) {
	[$id, $code] = issueSms(7, $oid);
	checkConfirmation(opConfirmConsumeOperation($code) === 'oper_wrong' && !(int)confirmationRow($id)['hTag'], 'Wrong operation owner or kind');
}

// Two readers see hTag=0 before either tries the conditional write.
$_SESSION = [];
checkConfirmation((bool)opConfirmPrepare(8, 'SECLOGIN', ['url'=>'cabinet','remember'=>false], 'account/login'), 'Email not queued');
$mail = json_decode($pdo->query("SELECT jPayload FROM Jobs WHERE jType='email' ORDER BY jID DESC LIMIT 1")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
checkConfirmation(preg_match('/confirm\?code=([0-9a-f]{32})/', $mail['message'], $match) === 1, 'Long link lost');
$_SESSION = [];
$first = $db->fetch1Row($db->select('Hist', '*', 'hOper=? and hMemo=?', ['CONFIRM', opConfirmCodeMemo($match[1])]));
$second = confirmationRow((int)$first['hID']);
$_SESSION['_uid'] = 8;
$pdo->exec("INSERT INTO Opers VALUES (45,8,'CASHOUT',2,0)");
[$pending, $pendingCode] = issueSms(8, 45);
checkConfirmation(opConfirmClaim($first) && !opConfirmClaim($second), 'Both concurrent readers claimed the same row');
opConfirmReleaseSms((int)$first['hID']);
checkConfirmation($_SESSION['_confirm_code_mode'] === 'short' && opConfirmConsumeOperation($pendingCode)['oid'] === 45,
	'Email confirmation lost a later SMS');
opConfirmReleaseSms($pending);
checkConfirmation(!isset($_SESSION['_confirm_sms']), 'Completed SMS still bound');
// A fresh browser cannot request another message until it has authenticated as the owner.
$_SESSION = [];
$_cfg['Confirm_Expire'] = 10;
checkConfirmation((bool)opConfirmPrepare(7, 'RSTPASS', [], 'account/reset_pass'), 'Recovery email not queued');
checkConfirmation(opConfirmPendingMail(7) === null && opConfirmResendResult(7) === ['*Denied'], 'Guest email resend');
$_SESSION = ['_uid'=>8];
checkConfirmation(opConfirmPendingMail(7) === null && opConfirmResendResult(7) === ['*Denied'], 'Wrong email owner');
$_SESSION = ['_uid'=>7];
$pendingMail = opConfirmPendingMail(7);
checkConfirmation($pendingMail !== null && !isset($_SESSION['_confirm_code_mode']), 'Lost pending email in a fresh login');
checkConfirmation(opConfirmResendResult(7)[0] !== 'Completed', 'Cooldown not enforced');
$id = (int)$pendingMail['hID'];
$pdo->exec("UPDATE Hist SET hTS=" . timeToStamp(time() - 75) . " WHERE hID=$id");
$_GS['client_ip'] = '192.0.2.8';
checkConfirmation(opConfirmPendingMail(7) === null && opConfirmResendResult(7) === ['*Denied'], 'Different IP resend');
$_GS['client_ip'] = '192.0.2.7';
$countMail = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM Jobs WHERE jType='email'")->fetchColumn();
$before = $countMail();
checkConfirmation(opConfirmResendResult(7) === ['Completed', 'confirm?resent'] && $countMail() === $before + 1,
	'Bound authenticated recovery resend failed');
$id = (int)opConfirmPendingMail(7)['hID'];
$pdo->exec("UPDATE Hist SET hTag=1 WHERE hID=$id");
checkConfirmation(opConfirmPendingMail(7) === null && opConfirmResendResult(7) === ['*Denied'], 'Completed email resend');
$pdo->exec("UPDATE Hist SET hTag=0, hTS=" . timeToStamp(time() - 601) . " WHERE hID=$id");
checkConfirmation(opConfirmPendingMail(7) === null && opConfirmResendResult(7) === ['*Denied'], 'Expired email resend');
echo "Confirmation scope tests passed.\n";
