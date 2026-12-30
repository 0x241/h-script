<?php
declare(strict_types=1);

use HScript\Template\View;
use HScript\Util\StringHelper;

if (!isset($db, $_cfg)) { http_response_code(404); exit; }

// A non-hash is invalid for both native password_verify paths, including legacy accounts.
const HSID_ONLY = '!hsid-only!';

function hsIdPasswordlessCompatible(array $cfg): bool
{
    return in_array((int)($cfg['Account_RegMode'] ?? 0), [1, 2], true)
        && empty($cfg['Account_RegConfirm']) && empty($cfg['SMS_REG'])
        && empty($cfg['Sec_MinSQA']) && empty($cfg['Const_NoLogins'])
        && empty($cfg['Account_PassRegx']) && (int)($cfg['Account_MinPass'] ?? 0) <= 64;
}

function hsIdCanSignup(array $cfg): bool
{
    return hsIdPasswordlessCompatible($cfg)
        && !empty($cfg['HSID_Enabled']) && !empty($cfg['HSID_Registration'])
        && !empty($cfg['HSID_Passwordless']) && empty($cfg['Sec_LockSite'])
        && empty($cfg['Sys_LockSite']) && empty($_SESSION['_impersonator_uid'])
        && !_uid();
}

function hsIdOnlyCount(PDO $pdo): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM HsIdLink h JOIN Users u ON h.uid=u.uID WHERE u.uPass='!hsid-only!'")->fetchColumn();
}

// Use HS validation without accepting a user password in this flow. The temporary hash
// is replaced inside the same transaction, before the account is activated.
function hsIdTransient(array $fields): array
{
    $fields['uPass'] = $fields['Pass2'] = bin2hex(random_bytes(32));
    return $fields;
}

// Called only after the native form certificate, CAPTCHA and registration rate checks.
function hsIdSignupStart(array $input): never
{
    global $_cfg;
    $proof = $_SESSION['hsid_signup_proof'] ?? [];
    if (!hsIdCanSignup($_cfg) || ($proof['expires'] ?? 0) <= time()
        || !is_string($_POST['hsid_signup'] ?? null)
        || !hash_equals($proof['nonce'], $_POST['hsid_signup'])
        || isset($_POST['uPass']) || isset($_POST['Pass2'])) {
        hsIdError(403, hsIdText('error.signup_proof'));
    }
    if (($_POST['hsid_consent'] ?? '') !== '1') View::setError('must_agree', 'register_frm');
    $fields = array_intersect_key($input, array_flip(['uLogin','uMail','uRef','aName','aCountry','Agree']));
    foreach ($fields as $value) {
        if (!is_scalar($value) || strlen((string)$value) > 255) hsIdError(400, hsIdText('error.signup_fields'));
    }
    if (empty($fields['Agree'])) View::setError('must_agree', 'register_frm');
    $check = hsIdTransient($fields);
    View::setError(opRegisterUserCheck($check), 'register_frm');
    $alias = $check['uLogin'];
    if (!is_string($alias) || strlen($alias) > 100 || preg_match('/[\x00-\x1f\x7f]/', $alias))
        View::setError('login_wrong', 'register_frm');
    unset($_SESSION['hsid_signup_proof'], $_SESSION['hsid_registration_until']);
    hsIdStart('signup', ['uLogin'=>$alias], ['hash'=>$proof['hash'], 'fields'=>$fields]);
}

// Explicit second consent, for the submitted local username and the *same* ID.
function hsIdSignupFinish(array $tx, string $hash, string $receipt): never
{
    global $_cfg, $hsDb;
    if (!hsIdCanSignup($_cfg) || !hash_equals($tx['extra']['hash'], $hash) || hsIdFind($hash))
        hsIdError(409, hsIdText('error.signup_changed'));
    useLib('account/register');
    $hsDb->beginTransaction();
    try {
        // Serialize against disabling sign-in or either registration option.
        $flags = $hsDb->query("SELECT Prop, Val FROM Cfg WHERE Module='HSID' AND Prop IN ('Enabled','Registration','Passwordless') FOR UPDATE")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($flags) !== 3 || array_filter($flags, fn($v) => (string)$v !== '1'))
            hsIdError(409, hsIdText('error.passwordless_disabled'));
        $uid = opRegisterPrepare(hsIdTransient($tx['extra']['fields']));
        if (!(is_int($uid) || (is_string($uid) && ctype_digit($uid))) || (int)$uid <= 1)
            hsIdError(409, hsIdText('error.signup_unavailable'));
        $uid = (int)$uid;
        $q = $hsDb->prepare("UPDATE Users SET uPass=?,uPTS=? WHERE uID=? AND uState=0 AND uLevel=1");
        $q->execute([HSID_ONLY, timeToStamp(), $uid]);
        if ($q->rowCount() !== 1) throw new RuntimeException();
        $hsDb->prepare('INSERT INTO HsIdLink(subjectHash,uid) VALUES(?,?)')->execute([$hash,$uid]);
        $row = opReadUser($uid);
        if (!$row || $row['uLogin'] !== $tx['extra']['fields']['uLogin'] || !empty($row['aGA'])) throw new RuntimeException();
        hsIdConfirm($hash,$receipt,$row);
        if (opRegisterComplete($uid, '', '', true) !== true) throw new RuntimeException();
        $hsDb->commit();
    } catch (Throwable) {
        hsIdError(409, hsIdText('error.signup_failed'));
    }
    if (!empty($_cfg['Account_RegLogin'])) {
        hsIdUser($uid);
        opLogin($uid, moduleToLink('cabinet'));
    }
    // A callback never hosts the next POST. Its no-referrer policy suppresses Origin.
    $_SESSION['hsid_created']=time()+120;
    hsIdBack();
}

function hsIdBackupFinish(array $tx, string $hash, string $receipt): never
{
    $uid = $tx['uid'];
    $row = hsIdUser($uid);
    if ($row['uPass'] !== HSID_ONLY || hsIdFind($hash) !== $uid)
        hsIdError(409,hsIdText('error.verify_same_id'));
    hsIdConfirm($hash, $receipt, $row);
    $_SESSION['hsid_backup'] = ['uid'=>$uid, 'hash'=>$hash, 'expires'=>time()+180, 'nonce'=>bin2hex(random_bytes(24))];
    hsIdBack();
}

function hsIdSetBackup(int $uid): never
{
    global $db, $hsDb, $_cfg, $_GS;
    $proof = $_SESSION['hsid_backup'] ?? [];
    unset($_SESSION['hsid_backup']);
    hsIdLimit('backup',5);
    $row = hsIdUser($uid);
    if (($proof['uid'] ?? null) !== $uid || $proof['expires'] <= time() || $row['uPass'] !== HSID_ONLY
        || !is_string($_POST['nonce'] ?? null) || !hash_equals($proof['nonce'],$_POST['nonce'])
        || hsIdFind($proof['hash']) !== $uid || !empty($_GS['demo']))
        hsIdError(403, hsIdText('error.verify_again'));
    if (!empty($row['aGA']) && !hsIdFactor($db,$uid,$row['aGA'],$_POST['GA']??'',$_GS['client_ip'],time()))
        hsIdError(403,hsIdText('error.factor'));
    if (!empty($_cfg['Sec_MinPIN']) && (!is_string($_POST['pin'] ?? null)
        || !verifyPasswordWithLegacyDigest($_POST['pin'],$row['uPIN'],$_cfg['Const_Salt'],false)))
        hsIdError(403,hsIdText('error.pin'));
    $pass = $_POST['newpass'] ?? null;
    if (!is_string($pass) || $pass !== ($_POST['repeat'] ?? null) || StringHelper::sEmpty($pass)
        || strlen($pass) < max(12,(int)($_cfg['Account_MinPass'] ?? 0)) || strlen($pass) > 72
        || str_contains($pass,"\0") || (!empty($_cfg['Account_PassRegx']) && !preg_match($_cfg['Account_PassRegx'],$pass)))
        hsIdError(400,hsIdText('error.password'));
    $q = $hsDb->prepare('UPDATE Users u JOIN HsIdLink h ON h.uid=u.uID JOIN AddInfo a ON a.auID=u.uID
        SET u.uPass=?,u.uPTS=? WHERE u.uID=? AND h.subjectHash=? AND u.uPass=? AND u.uLevel=1 AND u.uState=1 AND a.aGA <=> ? AND u.uPIN <=> ?');
    $q->execute([hashPassword($pass),timeToStamp(),$uid,$proof['hash'],HSID_ONLY,$row['aGA'],$row['uPIN']]);
    if ($q->rowCount() !== 1) hsIdError(409,hsIdText('error.settings_changed'));
    opAddHist('CHG_PASS',$uid);
    startSessionSafely(true);
    $_SESSION['_lts'] = time();
    hsIdBack();
}

function hsIdBackupForm(array $user): never
{
    global $_cfg;
    echo '<p id="hsid-only">'.hsIdHtml('backup.intro').'</p>';
    $proof = $_SESSION['hsid_backup'] ?? [];
    echo '<form method="post" action="/hsid/index.php">';
    hsIdField();
    if (($proof['uid'] ?? 0) === (int)$user['uID'] && $proof['expires'] > time()) {
        echo '<input type="hidden" name="action" value="backup-save"><input type="hidden" name="nonce" value="'.hsIdEsc($proof['nonce']).'">';
        foreach (['newpass'=>hsIdHtml('backup.password'),'repeat'=>hsIdHtml('backup.repeat')] as $k=>$title)
            echo '<label>'.$title.'<input type="password" autocomplete="new-password" minlength="12" maxlength="72" name="'.$k.'" required></label>';
        echo '<p>'.hsIdHtml('backup.length').'</p>';
        if (!empty($_cfg['Sec_MinPIN'])) echo '<label>'.hsIdHtml('backup.pin').'<input type="password" name="pin" autocomplete="off" required></label>';
        if (!empty($user['aGA'])) echo '<label>'.hsIdHtml('factor.code').'<input type="text" inputmode="numeric" autocomplete="one-time-code" name="GA" required></label>';
        echo '<button id="hsid-save-backup">'.hsIdHtml('backup.save').'</button>';
    } else {
        echo '<input type="hidden" name="action" value="backup"><button id="hsid-backup">'.hsIdHtml('backup.verify').'</button>';
    }
    echo '</form><form method="post">';
    hsIdField();
    echo '<input type="hidden" name="action" value="end"><button name="end" class="small">'.hsIdHtml('account.logout').'</button></form>';
    hsIdEnd();
}
