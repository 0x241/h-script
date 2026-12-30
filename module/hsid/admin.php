<?php
declare(strict_types=1);

use HScript\Cache\CatalogCache;
use HScript\Security\SessionCsrf;

$_auth = 99;
require_once 'module/auth.php';
require_once __DIR__.'/pair.php';
require_once __DIR__.'/passwordless.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if (empty($_user['uID']) || (int)$_user['uLevel'] !== 99 || !empty($_SESSION['_impersonator_uid'])) {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!empty($_SESSION['hsid_return']['show']) && empty($_GET)) hsIdPairForm();
    header('Location: '.HSID_SETTINGS, true, 302);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$apply = $_POST['apply'] ?? '';
if (!SessionCsrf::validRequest($_POST['session_csrf'] ?? null)
    || !in_array($apply, ['1', 'pair', 'finish'], true) || !empty($_GS['demo'])) {
    http_response_code(403);
    exit(hsIdHtml('error.request'));
}
$pdo = $db->link;
if ($apply !== '1') {
    try {
        if ($apply === 'pair') hsIdPairBegin($pdo);
        hsIdPairFinish();
        $new = ['Enabled'=>1, 'Registration'=>0, 'Passwordless'=>0];
    } catch (Throwable) {
        $_SESSION['hsid_notice'] = $apply === 'pair' ? 'setup' : 'retry';
        header('Location: '.HSID_SETTINGS, true, 303);
        exit;
    }
} else {
    if (!HsIdTransport::matchesProject()) { http_response_code(403); exit; }
    $new = [];
    foreach (['Enabled', 'Registration', 'Passwordless'] as $key) {
        $field = strtolower($key);
        if (isset($_POST[$field]) && $_POST[$field] !== '1') { http_response_code(400); exit; }
        $new[$key] = (int)isset($_POST[$field]);
    }
    $new['Passwordless'] = (int)($new['Passwordless'] && $new['Enabled'] && $new['Registration']
        && hsIdPasswordlessCompatible($_cfg));
}

try {
    // Schema provisioning precedes the transaction because MySQL DDL may commit implicitly.
    [$ready] = hsIdSchema($pdo, false);
    if (!$ready) {
        if (HsIdStorage::automatic()) throw new RuntimeException();
        hsIdSchema($pdo, true);
        $catalogCache->invalidate(CatalogCache::CONFIG);
    }
    $pdo->beginTransaction();
    $old = $pdo->query("SELECT Prop,Val FROM Cfg WHERE Module='HSID' AND Prop IN ('Enabled','Registration','Passwordless') FOR UPDATE")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (count($old) !== 3) throw new RuntimeException();
    if (!$new['Enabled'] && hsIdOnlyCount($pdo) > 0) {
        $pdo->rollBack();
        http_response_code(409);
        exit(hsIdHtml('error.only_users'));
    }
    $sql = $pdo->prepare("UPDATE Cfg SET Val=? WHERE Module='HSID' AND Prop=?");
    foreach ($new as $prop=>$val) {
        if ((int)$old[$prop] !== $val) $sql->execute([$val, $prop]);
    }
    // A previous status response may have been lost after ID committed.
    if ((int)$old['Enabled'] !== $new['Enabled'] || HsIdStorage::automatic()) {
        $binding = hsIdRemote(['action'=>'ping']);
        if (($binding['ok'] ?? null) !== true || ($binding['projectOrigin'] ?? null) !== hsIdProjectOrigin())
            throw new RuntimeException();
        $ack = hsIdRemote(['action'=>'status', 'enabled'=>(bool)$new['Enabled']]);
        if (($ack['ok'] ?? null) !== true) throw new RuntimeException();
    }
    $pdo->commit();
    $catalogCache->invalidate(CatalogCache::CONFIG);
    $_SESSION['hsid_changed'] = true;
    unset($_SESSION['hsid_notice']);
} catch (Throwable) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($apply === 'finish') {
        $_SESSION['hsid_notice'] = 'sync';
        header('Location: '.HSID_SETTINGS, true, 303);
        exit;
    }
    http_response_code(503);
    exit(hsIdHtml('error.save'));
}
header('Location: '.HSID_SETTINGS, true, 303);
exit;
