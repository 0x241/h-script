<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/module/account/register/lib.php';

final class RegistrationDbStub
{
	public string $conflict = '';
	private array $users = array(
		'sponsor' => 42,
		'self' => 7,
	);

	public function count(string $table, string $where = '', array $params = array()): int
	{
		return (int)($this->conflict !== '' && str_contains($where, $this->conflict . '=?'));
	}

	public function select(string $table, string $fields = '*', string $where = '', array $params = array()): array
	{
		return array('params' => $params);
	}

	public function fetch1(array $query): int
	{
		$login = (string)($query['params'][0] ?? '');
		return (int)($this->users[$login] ?? 0);
	}
}

$assertSame = static function ($expected, $actual, string $case): void
{
	if ($expected !== $actual)
		throw new RuntimeException($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
};

$params = static function (string $login, string $referrer = ''): array
{
	return array(
		'aName' => 'Test user',
		'uLogin' => $login,
		'uMail' => $login . '@example.com',
		'uPass' => 'test-password',
		'Pass2' => 'test-password',
		'uRef' => $referrer,
	);
};

$db = new RegistrationDbStub();
$_cfg = array(
	'Account_UseName' => 0,
	'Const_NoLogins' => 0,
	'Account_MinLogin' => 3,
	'Account_LoginRegx' => '',
	'Account_MinPass' => 8,
	'Account_PassRegx' => '',
	'Sec_MinPIN' => 0,
	'SMS_REG' => 0,
	'Account_RegMode' => 2,
	'Sec_MinSQA' => 0,
);

$adminWithoutReferrer = $params('admin-created');
$assertSame(true, opRegisterUserCheck($adminWithoutReferrer, 0, true), 'admin can omit inviter');
$assertSame(0, $adminWithoutReferrer['uRef'], 'empty admin inviter is stored as zero');

$publicWithoutReferrer = $params('public-created');
$assertSame('ref_empty', opRegisterUserCheck($publicWithoutReferrer, 0, false), 'public required-referrer mode is unchanged');

$adminWithReferrer = $params('admin-referred', 'sponsor');
$assertSame(true, opRegisterUserCheck($adminWithReferrer, 0, true), 'admin inviter is accepted');
$assertSame(42, $adminWithReferrer['uRef'], 'admin inviter login resolves to user id');

$adminWithUnknownReferrer = $params('admin-unknown', 'missing');
$assertSame('ref_not_found', opRegisterUserCheck($adminWithUnknownReferrer, 0, true), 'unknown admin inviter is rejected');

$adminSelfReferrer = $params('self-edit', 'self');
$adminSelfReferrer['uPass'] = '';
$assertSame('ref_is_self', opRegisterUserCheck($adminSelfReferrer, 7, true), 'self invitation is rejected');

$publicWithReferrer = $params('public-referred', 'sponsor');
$assertSame(true, opRegisterUserCheck($publicWithReferrer), 'public registration with a referrer');
$assertSame(42, $publicWithReferrer['uRef'], 'public inviter resolves to user id');

$_cfg['Account_RegMode'] = 1;
$openRegistration = $params('public-open');
$assertSame(true, opRegisterUserCheck($openRegistration), 'open registration does not require an inviter');

$_cfg['Account_RegMode'] = 3;

$adminInviteMode = $params('admin-invite');
$assertSame(true, opRegisterUserCheck($adminInviteMode, 0, true), 'admin can create user in invite-only mode');

$publicWithoutInvite = $params('public-no-invite');
$assertSame('inv_empty', opRegisterUserCheck($publicWithoutInvite, 0, false), 'public invite-only registration rejected when invite empty');

$publicWithInvite = $params('public-with-invite');
$publicWithInvite['Invite'] = 'arbitrary-invite-code';
$assertSame('inv_empty', opRegisterUserCheck($publicWithInvite, 0, false), 'public invite-only registration rejected with arbitrary invite');

$_cfg['Account_RegMode'] = 1;
foreach (['uMail' => 'mail_used', 'uLogin' => 'login_used'] as $field => $error) {
	$db->conflict = $field;
	$data = $params('fixture');
	$assertSame('multi_reg', opRegisterUserCheck($data), 'uniform public conflict');
	$data = $params('fixture');
	$assertSame($error, opRegisterUserCheck($data, 0, true), 'admin conflict');
	$data = $params('fixture');
	$data['Pass2'] = '';
	$assertSame('pass_not_equal', opRegisterUserCheck($data), 'validation before conflict');
}

// The retired AJAX handler must never consult the database or echo a count.
unset($db);
foreach (['chkmail', 'chklogin', 'unknown'] as $action) {
	$_REQUEST = ['do' => $action, 'mail' => 'fixture@example.com', 'login' => 'fixture'];
	ob_start();
	require dirname(__DIR__) . '/module/account/register/ajax.php';
	$assertSame('', ob_get_clean(), 'empty availability response');
	$assertSame(204, http_response_code(), 'uniform availability status');
}

echo "Account registration tests passed.\n";
