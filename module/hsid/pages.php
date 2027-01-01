<?php
declare(strict_types=1);

use HScript\Template\View;

if (!isset($db, $_cfg)) { http_response_code(404); exit; }

require_once __DIR__.'/client.php';
require_once __DIR__.'/passwordless.php';
require_once __DIR__.'/text.php';

// Never start a remote request or provision storage while rendering a native page.
function hsIdPanel(string $area): void
{
    global $_user, $_cfg, $db;
    if ($area === 'admin') {
        if ((int)($_user['uLevel'] ?? 0) === 99 && !empty($_user['uID']) && empty($_SESSION['_impersonator_uid'])) {
            hsIdAdminPanel($db->link);
        }
        return;
    }
    $enabled = !empty($_cfg['HSID_Enabled']);
    if ($area === 'profile') View::setPage('hsid_only', ($_user['uPass'] ?? '') === HSID_ONLY, 0);
    if (!isset($_cfg['HSID_Enabled']) || !empty($_SESSION['_impersonator_uid'])
        || (!$enabled && $area !== 'profile') || !HsIdTransport::matchesProject()) return;
    if ($area === 'login') {
        View::setPage('hsid_login', empty($_cfg['Sec_LockSite']) && empty($_cfg['Sys_LockSite']), 0);
        View::setPage('hsid_created_recently', ($_SESSION['hsid_just_created'] ?? 0) > time(), 0);
        return;
    }
    if ($area === 'register') {
        if (empty($_cfg['HSID_Registration']) || !empty($_cfg['Sec_LockSite'])
            || !empty($_cfg['Sys_LockSite']) || !empty($_user['uID'])) return;
        $continuing = ($_SESSION['hsid_registration_until'] ?? 0) > time();
        // A manually entered ?done URL cannot prove completion.
        if ($continuing && $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['done'])) {
            $done = fullURL(moduleToLink('account/register').'?done');
            if (($_SESSION['_show_info'][$done][0] ?? null) === 'Completed') {
                unset($_SESSION['_show_info'][$done], $_SESSION['hsid_registration_until']);
                $_SESSION['hsid_just_created'] = time()+300;
                header('Cache-Control: private, no-store');
                header('Location: /login?url=hsid%2Findex.php', true, 303);
                exit;
            }
        }
        try { $projects = hsIdOrigin().'/projects'; } catch (Throwable) { return; }
        View::setPage('hsid_register', true, 0);
        View::setPage('hsid_projects', $projects, 0);
        View::setPage('hsid_continue', $continuing, 0);
        $proof = $_SESSION['hsid_signup_proof'] ?? [];
        if ($continuing && hsIdCanSignup($_cfg) && ($proof['expires'] ?? 0) > time()) {
            header('Cache-Control: no-store, private');
            View::setPage('hsid_signup', $proof['nonce'], 0);
        }
        return;
    }
    if (empty($_user['uID']) || (int)$_user['uLevel'] !== 1) return;
    if ($area === 'cabinet') View::setPage('hsid_cabinet', true, 0);
    if ($area === 'profile') {
        try {
            $q = $db->link->prepare('SELECT 1 FROM HsIdLink WHERE uid=?');
            $q->execute([(int)$_user['uID']]);
            $linked = (bool)$q->fetchColumn();
        } catch (PDOException) {
            // A partial restore must not lock users out of site settings.
            return;
        }
        View::setPage('hsid_profile', $enabled || $linked, 0);
        View::setPage('hsid_linked', $linked, 0);
    }
}

function hsIdAdminPanel(PDO $pdo): void
{
    global $_cfg, $_GS;
    require_once __DIR__.'/pair.php';
    View::setPage('hsid_admin', true, 0);
    View::setPage('hsid_notice', $_SESSION['hsid_notice'] ?? '', 0);
    View::setPage('hsid_changed', !empty($_SESSION['hsid_changed']), 0);
    unset($_SESSION['hsid_notice'], $_SESSION['hsid_changed']);
    $reserved = HsIdStorage::automatic() && hsIdReservedDomain(strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    View::setPage('hsid_reserved', $reserved, 0);
    View::setPage('hsid_registration', in_array((int)($_cfg['Account_RegMode'] ?? 0), [1, 2], true), 0);
    View::setPage('hsid_compatible', hsIdPasswordlessCompatible($_cfg), 0);
    View::setPage('hsid_count', 0, 0);
    if (!empty($_GS['demo']) || $reserved) return;
    try {
        if (HsIdStorage::automatic() && !file_exists(HsIdStorage::configFile())) {
            if (!empty($_cfg['HSID_Enabled'])) throw new RuntimeException();
            View::setPage('hsid_origin', hsIdPairOrigin(), 0);
            View::setPage('hsid_pair', true, 0);
            return;
        }
        if (!HsIdTransport::matchesProject()) throw new RuntimeException();
        View::setPage('hsid_installations', hsIdOrigin().'/installations', 0);
        [$ready] = hsIdSchema($pdo, false);
        if (!$ready) {
            // A manually provisioned credential may predate the optional tables.
            if (HsIdStorage::automatic() || isset($_cfg['HSID_Enabled'])) throw new RuntimeException();
            return;
        }
        View::setPage('hsid_only_count', hsIdOnlyCount($pdo), 0);
        View::setPage('hsid_count', (int)$pdo->query('SELECT COUNT(*) FROM HsIdLink')->fetchColumn(), 0);
    } catch (Throwable) {
        View::setPage('hsid_unavailable', true, 0);
    }
}
