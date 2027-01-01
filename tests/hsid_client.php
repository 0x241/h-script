<?php
declare(strict_types=1);

use HScript\Security\SessionCsrf;
use HScript\Template\View;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Offline only. Do not read a deployment configuration or connect to a database.
$root = dirname(__DIR__);
chdir($root);
require 'vendor/autoload.php';
require 'module/_config.php';
$db = (object)['link'=>new class extends PDO { public function __construct() {} }];
$_cfg = [];
require 'module/hsid/pages.php';
require 'module/hsid/pair.php';
require 'module/hsid/state.php';

$checks = 0;
$check = static function (bool $ok, string $why) use (&$checks): void {
    if (!$ok) throw new RuntimeException($why);
    ++$checks;
};
$reject = static function (callable $attempt, string $why) use ($check): void {
    try { $attempt(); } catch (HsIdRemoteError) { $check(true, $why); return; }
    throw new RuntimeException($why);
};
$dir = realpath(sys_get_temp_dir()).'/hs-id-'.bin2hex(random_bytes(16));
putenv('HSID_CONFIG_FILE');
putenv('HSID_PRIVATE_DIR='.$dir);
putenv('APP_DOMAIN=shop.example.org');
putenv('TRUSTED_PROXY_CIDRS=127.0.0.1/32');
$_SERVER['DOCUMENT_ROOT'] = $root;
$_SERVER['HTTP_HOST'] = 'shop.example.org';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTPS'] = 'on';
$_GS['lang'] = 'en';
$_GS['demo'] = false;
$_user = ['uID'=>2, 'uState'=>1, 'uLevel'=>90];
session_start();

try {
    $context = new ReflectionProperty(View::class, 'context');
    $twig = new Environment(new FilesystemLoader('tpl'), ['autoescape'=>'html']);
    $twig->addFunction(new TwigFunction('_t', [View::class, 'tplTranslate']));
    $twig->addFunction(new TwigFunction('isset', [View::class, 'tplIsset']));
    foreach (glob('tpl/hsid/*.twig') as $template) $twig->load(substr($template, 4));
    foreach (['login', 'register', 'profile', 'cabinet', 'admin'] as $area) hsIdPanel($area);
    $view = $context->getValue();
    $check(empty($view['hsid_admin']) && empty($view['hsid_register'])
        && empty($view['hsid_login']) && empty($view['hsid_profile']) && empty($view['hsid_cabinet']),
        'Unconfigured client must not replace native controls');
    $adminRoute = $_rwlinks['hsid/admin'];
    $check($adminRoute[0] === 'admin/hsid' && $adminRoute['admin_level'] === 99 &&
        $adminRoute['audience'] === 'authenticated', 'Keep the protected pairing and save handler');
    $check(str_ends_with($adminRoute['admin'], '/-') &&
        HSID_SETTINGS === '/'.$_rwlinks['account/admin/setup'][0].'#hsid-settings',
        'ID belongs to account settings without a separate menu item or pin');
    $reject('hsIdPairBrowser', 'Role 90');
    $_user['uLevel'] = 99;
    $_SESSION['_impersonator_uid'] = 3;
    $reject('hsIdPairBrowser', 'Impersonation');
    unset($_SESSION['_impersonator_uid']);
    $_GS['demo'] = true;
    $reject('hsIdPairBrowser', 'Demo');
    hsIdPanel('admin');
    foreach (['en','ru'] as $locale) {
        $_GS['lang'] = $locale;
        $html = $twig->render('hsid/admin.twig', ['demo'=>true, 'hsid_reserved'=>true] + $context->getValue());
        $check(str_contains($html, 'hsid-settings') && str_contains($html, 'h-script.com') &&
            str_contains($html, '<fieldset disabled>') && !str_contains($html, 'hsid-save') &&
            !str_contains($html, 'hsid.admin.'), 'Read-only preview '.$locale);
    }
    $_GS['demo'] = false;
    hsIdPanel('admin');
    $check(!is_dir($dir) && !empty($context->getValue()['hsid_pair']), 'No provisioning on page view');
    $check(!SessionCsrf::validRequest(SessionCsrf::token()), 'GET must not mutate');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    // A panel must never consume a native POST, even when registration is closed.
    foreach ([0, 3, 1, 2] as $mode) {
        foreach ([[], ['HSID_Enabled'=>0, 'HSID_Registration'=>1]] as $options) {
            $_cfg = ['Account_RegMode'=>$mode] + $options;
            hsIdPanel('register');
            $check(empty($context->getValue()['hsid_register']), 'No ID controls for native POST');
        }
    }
    $_cfg = [];
    $registration = php_strip_whitespace('module/account/register/index.php');
    $previous = -1;
    foreach (["View::sendedForm('', 'register_frm')", "View::checkFormSecurity('register_frm')",
        'in_array($registrationMode, [1, 2], true)', "View::setError(\$registrationMode === 3 ? 'inv_empty' : 'registration_closed'",
        'hsIdSignupStart(', 'opRegisterPrepare(', 'opRegisterComplete('] as $step) {
        $at = strpos($registration, $step);
        $check($at !== false && $at > $previous, 'Native registration guard order: '.$step);
        $previous = $at;
    }
    $check(!SessionCsrf::validRequest(null) && SessionCsrf::validRequest(SessionCsrf::token()), 'Session CSRF');
    $_SERVER['HTTP_ORIGIN'] = 'https://other.example.org';
    $check(!SessionCsrf::validRequest(SessionCsrf::token()), 'Cross-origin POST');
    unset($_SERVER['HTTP_ORIGIN']);

    $state = bin2hex(random_bytes(24));
    $_SESSION['hsid_tx'] = ['state'=>$state, 'uid'=>2, 'expires'=>time()+60];
    $check(hsIdConsumeState($state, 2) === null, 'Wrong callback method');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $check(hsIdConsumeState($state, 1) === null && hsIdConsumeState([], 2) === null &&
        hsIdConsumeState('wrong', 2) === null, 'State and local user binding');
    $check(hsIdConsumeState($state, 2) !== null && hsIdConsumeState($state,2) === null, 'One-use callback');
    $_SESSION['hsid_tx'] = ['state'=>$state, 'uid'=>2, 'expires'=>time()];
    $check(hsIdConsumeState($state, 2) === null, 'Expired callback');
    foreach (['h-script.com', 'demo.h-script.com', 'shop.local', '127.0.0.1', 'shop.example.org:443'] as $host) {
        putenv('APP_DOMAIN='.$host);
        $_SERVER['HTTP_HOST'] = $host;
        $reject('hsIdPairOrigin', 'Invalid domain');
    }
    putenv('APP_DOMAIN=shop.example.org');
    $_SERVER['HTTP_HOST'] = 'other.example.org';
    $reject('hsIdPairOrigin', 'Noncanonical host');
    $_SERVER['HTTP_HOST'] = 'shop.example.org';
    $_SERVER['HTTPS'] = 'off';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    $reject('hsIdPairOrigin', 'Untrusted proxy');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $origin = hsIdPairOrigin();
    $check($origin === 'https://shop.example.org', 'Trusted proxy');
    putenv('HSID_CONFIG_FILE='.$dir.'/missing.json');
    $reject(static fn()=>new HsIdStorage(), 'Missing manual profile must not trigger pairing');
    putenv('HSID_CONFIG_FILE');
    putenv('HSID_PRIVATE_DIR='.$root.'/private');
    $reject(static fn()=>new HsIdStorage(), 'Storage under webroot');
    putenv('HSID_PRIVATE_DIR='.$dir);
    $storage = new HsIdStorage();
    $reject(static fn()=>new HsIdStorage(), 'Concurrent setup');
    $url = hsIdPairRequest($storage, $origin, hsIdPairBrowser(), null);
    $pending = HsIdStorage::pending();
    $check(!str_contains($url, $pending['secret']) && str_contains($url, hash('sha256', $pending['secret'])), 'Redacted request');
    $check(hsIdPairPending($pending['request'], true) === $pending, 'Valid request');
    $check((fileperms($dir) & 0777) === 0700 && (fileperms($dir.'/pending.json') & 0777) === 0600, 'Private permissions');
    $_user['uID']++;
    $reject(static fn()=>hsIdPairPending($pending['request'], true), 'Other administrator');
    $storage->write(['expires'=>0] + $pending);
    $reject(static fn()=>hsIdPairPending($pending['request'], false), 'Expired proof');
    $storage->clear();
    $storage->write(['projectOrigin'=>$origin], true);
    $reject(static fn()=>$storage->write([],true), 'Never replace an existing key');
    $check(!HsIdTransport::matchesProject(), 'Incomplete configuration');
    // Test the link separately from schema readiness. No database or network is needed.
    $manual = $dir.'/manual.json';
    putenv('HSID_CONFIG_FILE='.$manual);
    try {
        foreach (['https://id.h-script.com', 'https://identity.example.org:8443'] as $idOrigin) {
            file_put_contents($manual, json_encode([
                'origin'=>$idOrigin, 'endpoint'=>'https://api.example.org/v1/hs/dispatch',
                'projectOrigin'=>$origin, 'clientId'=>'offline', 'secret'=>str_repeat('a', 64),
            ], JSON_THROW_ON_ERROR));
            $check(HsIdTransport::matchesProject(), 'Manual project configuration');
            $context->setValue(null, []);
            hsIdPanel('admin');
            $link = $context->getValue()['hsid_installations'] ?? '';
            $check($link === $idOrigin.'/installations', 'Use the ID browser origin for My sites');
            foreach ([[], ['demo'=>true], ['hsid_reserved'=>true], ['hsid_unavailable'=>true], ['hsid_pair'=>true]] as $flags) {
                $html = $twig->render('hsid/admin.twig', $flags + ['hsid_installations'=>$link]);
                $check(str_contains($html, 'href="'.$link.'"') === !$flags, 'Only show My sites on writable settings');
            }
        }
    } finally {
        putenv('HSID_CONFIG_FILE');
        if (is_file($manual)) unlink($manual);
    }
    $check(hsIdPasswordlessCompatible(['Account_RegMode'=>2]), 'Local referral rules can be retained');
    foreach (['SMS_REG','Account_RegConfirm','Sec_MinSQA','Const_NoLogins','Account_PassRegx'] as $option) {
        $check(!hsIdPasswordlessCompatible(['Account_RegMode'=>1,$option=>1]), 'Incompatible policy '.$option);
    }
    $check(!hsIdPasswordlessCompatible(['Account_RegMode'=>3]), 'Invitation gate');
    $check(!verifyPasswordWithLegacyDigest(HSID_ONLY, HSID_ONLY, ''), 'Password sentinel cannot authenticate');
} finally {
    unset($storage);
    foreach (['pending.json', 'hsid.json', 'pair.lock'] as $file) {
        if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    }
    if (is_dir($dir)) rmdir($dir);
    session_destroy();
}
echo "H-Script ID passed $checks offline checks.\n";
