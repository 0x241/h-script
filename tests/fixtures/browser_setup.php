<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Only the disposable fixture database may configure these browser prerequisites.
if (getenv('H_SCRIPT_UPDATE_SERVICE_TEST') !== '1' || getenv('DB_NAME') !== 'fixture') exit(2);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$db = new HScript\Database\Connection();
if (!$db->open(getenv('DB_HOST'), getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASSWORD'))) exit(1);
// Keep brute-force protection enabled, allowing one bad attempt followed by a
// correct password. The installer default (1) intentionally requires e-mail recovery.
// Suppress admin login mail and IP-change confirmation on the isolated network.
// Password, CSRF and session authorization remain real.
foreach (array('Account' => array('LoginCaptcha' => 0), 'Sec' => array('BFC' => 3, 'IP' => 0), 'API' => array('Enabled' => 1), 'Sys' => array('NeedReConfig' => 0, 'AdminMail' => '')) as $module => $properties)
	foreach ($properties as $property => $value) $db->replace('Cfg', array('Module' => $module, 'Prop' => $property, 'Val' => $value));
$db->query("UPDATE AddInfo JOIN Users ON auID=uID SET aIPSec=0 WHERE uLogin='admin'");
foreach (array('phase4-user' => array(1, 1), 'phase4-peer' => array(1, 1), 'phase4-manager' => array(10, 1), 'phase4-owner-ru' => array(99, 1), 'phase4-admin' => array(90, 1), 'phase4-owner' => array(99, 1), 'phase4-disabled' => array(1, 0)) as $login => $roleAndState)
{
	$uid = $db->insert('Users', array(
		'uLogin' => $login,
		'uMail' => $login . '@fixture.invalid',
		'uPass' => hashPassword('synthetic-phase4-password'),
		'uLevel' => $roleAndState[0],
		'uState' => $roleAndState[1],
		'uLang' => $login === 'phase4-owner-ru' ? 'ru' : 'en',
	));
	// Simulate an upgrade with two retired shortcuts and a valid saved pin.
	if ($login === 'phase4-owner-ru')
		$db->insert('AddInfo', ['auID' => $uid, 'aName' => $login, 'aIPSec' => 0, 'aTZ' => 0, 'aNeedReConfig' => 0,
			'aMenuPins' => json_encode(['admin'=>['hsid/admin', 'system/admin/setup_collector', 'account/admin/setup']], JSON_THROW_ON_ERROR)]);
}
foreach (['image-user' => 1, 'image-editor' => 90, 'image-owner' => 99] as $login => $level)
{
	$uid = $db->insert('Users', [
		'uLogin' => $login, 'uMail' => $login . '@fixture.invalid', 'uPass' => hashPassword('synthetic-image-password'),
		'uLevel' => $level, 'uState' => 1, 'uLang' => $level === 99 ? 'ru' : 'en',
	]);
	$db->insert('AddInfo', ['auID' => $uid, 'aName' => $login, 'aIPSec' => 0, 'aTZ' => 0, 'aNeedReConfig' => 0]);
}
file_put_contents(dirname(__DIR__, 2) . '/upload/fixture.txt', 'Private fixture text');
// Old deployment flags must never bring the retired endpoints or service token panel back.
file_put_contents(dirname(__DIR__, 2) . '/_config.local.php', "<?php \$_cfg['telemetry_collector_enabled']='1'; \$_cfg['telemetry_collector_domain']='fixture.invalid'; \$_cfg['telemetry_ingestion_enabled']='0';");
// Real files prove server denial, not just a missing-file response.
foreach (array('sql', 'sql.gz', 'json', 'txt', 'css', 'php') as $suffix)
	file_put_contents(dirname(__DIR__, 2) . '/backup/probe.' . $suffix, 'SYNTHETIC_BACKUP_SECRET');
echo "Disposable browser fixture configured.\n";
