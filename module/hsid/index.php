<?php
declare(strict_types=1);
use HScript\Security\SessionCsrf;

require_once __DIR__.'/factor.php';
require_once __DIR__.'/shared.php';
$uid=_uid();
if($_SERVER['REQUEST_METHOD']==='POST'){
    if (!SessionCsrf::validRequest($_POST['session_csrf'] ?? null)) hsIdError(403, hsIdText('error.csrf'));
    $action=$_POST['action']??'';
    if($action==='end'&&$uid){hsIdUser($uid);opLoginOut('user');hsIdBack();}
    if($action==='unlink'&&$uid){
        if(hsIdUser($uid)['uPass']===HSID_ONLY)hsIdError(409,hsIdText('error.backup_required'));
        hsIdRecheck($uid);
        $hash=hsIdLocal($uid);
        if(!$hash||($_POST['remove']??'')!=='1')hsIdError(409,hsIdText('error.confirm_unlink'));
        $r=hsIdCall(['action'=>'unlink','hash'=>$hash]);
        if(($r['ok']??null)!==true)hsIdError(403,hsIdText('error.unlink_failed'));
        $hsDb->prepare('DELETE FROM HsIdLink WHERE uid=? AND subjectHash=?')->execute([$uid,$hash]);
        unset($_SESSION['hsid_tx']);
        hsIdBack();
    }
    hsIdReady();
    if($action==='backup'&&$uid){
        $row=hsIdUser($uid);
        if($row['uPass']!==HSID_ONLY||!hsIdLocal($uid)||!empty($_GS['demo']))hsIdError(403,hsIdText('error.backup_unavailable'));
        hsIdStart('backup',$row);
    }
    if($action==='backup-save'&&$uid)hsIdSetBackup($uid);
    if($action==='login'&&!$uid){
        unset($_SESSION['hsid_register_start'],$_SESSION['hsid_registration_until']);
        hsIdStart('login');
    }
    if($action==='register'&&!$uid){
        if(empty($_cfg['HSID_Registration'])||!in_array((int)($_cfg['Account_RegMode']??0),[1,2],true))hsIdError(403,hsIdText('error.signup_closed'));
        unset($_SESSION['hsid_unlinked'],$_SESSION['hsid_registration_until']);
        $_SESSION['hsid_register_start']=time()+300;
        hsIdStart('login');
    }
    if($action==='link'&&$uid&&!hsIdLocal($uid)&&($_POST['consent']??null)==='1')
        hsIdStart('link',hsIdRecheck($uid));
    if($action==='totp'&&!$uid){
        $proof=$_SESSION['hsid_factor']??null;unset($_SESSION['hsid_factor']);
        if(!$proof||$proof['expires']<time()||!hsIdValidReceipt($proof['receipt']??null))
            hsIdError(403,hsIdText('error.confirmation_expired'));
        $row=hsIdUser($proof['uid']);
        if(!hsIdFactor($db,$proof['uid'],(string)($row['aGA']??''),$_POST['GA']??'',$_GS['client_ip'],time()))
            hsIdError(403,hsIdText('error.invalid_code'));
        hsIdLogin($proof['uid'],$proof['hash'],$proof['receipt'],true);
    }
    hsIdError(400,hsIdText('error.link_consent'));
}
if($_SERVER['REQUEST_METHOD']!=='GET')hsIdError(405,hsIdText('error.method'));
if(!$uid){
    hsIdReady();
    if(($_SESSION['hsid_factor']['expires']??0)>time()){
        hsIdPage(hsIdText('factor.title'));
        ?><p><?=hsIdHtml('factor.intro')?></p><form method="post"><?php hsIdField();?>
        <input type="hidden" name="action" value="totp">
        <label><?=hsIdHtml('factor.code')?><input type="text" name="GA" pattern="[0-9]{6}" autocomplete="one-time-code" inputmode="numeric" maxlength="6" required></label><button><?=hsIdHtml('factor.confirm')?></button></form>
        <?php hsIdEnd();
    }
    if(($_SESSION['hsid_unlinked']??0)>time()){
        unset($_SESSION['hsid_unlinked']);
        $register=($_SESSION['hsid_register_start']??0)>time();
        unset($_SESSION['hsid_register_start']);
        if($register&&!empty($_cfg['HSID_Registration'])&&in_array((int)($_cfg['Account_RegMode']??0),[1,2],true)){
            $_SESSION['hsid_registration_until']=time()+900;
            header('Location: /registration',true,303);exit;
        }
        hsIdPage(hsIdText('account.link_title'));
        ?><p id="reason"><?=hsIdHtml('account.link_intro')?></p>
        <a class="button" id="local" href="/login?url=hsid%2Findex.php"><?=hsIdHtml('account.login')?></a>
        <?php if(!empty($_cfg['HSID_Registration'])&&in_array((int)$_cfg['Account_RegMode'],[1,2],true)):?>
        <p><a id="register" href="/registration"><?=hsIdHtml('account.register')?></a></p><p><?=hsIdHtml('account.after_register')?></p>
        <?php endif;hsIdEnd();
    }
    if(($_SESSION['hsid_created']??0)>time()){
        unset($_SESSION['hsid_created']);
        hsIdPage(hsIdText('account.created'));
        echo '<p id="hsid-created">'.hsIdHtml('account.created_text').'</p>';
        echo '<form method="post" action="/hsid/index.php">';
        hsIdField();
        echo '<input type="hidden" name="action" value="login"><button id="hsid-login">'.hsIdHtml('enter.login').'</button></form>';
        hsIdEnd();
    }
    hsIdPage(hsIdText('enter.login'));
    ?><p><?=hsIdHtml('enter.linked')?></p><form method="post"><?php hsIdField();?>
    <input type="hidden" name="action" value="login"><button id="hsid-login"><?=hsIdHtml('enter.login')?></button></form>
    <footer><a id="local" href="/login?url=hsid%2Findex.php"><?=hsIdHtml('account.password_login')?></a></footer>
    <?php hsIdEnd();
}
$user=hsIdUser($uid);
$linked=hsIdLocal($uid)!=='';
if(!$linked)hsIdReady();
hsIdPage($linked?hsIdText('account.connected'):hsIdText('account.connect'));
?>
<p id="current" data-uid="<?=$uid?>"><?=hsIdHtml('account.name')?> <strong><?=hsIdEsc($user['uLogin'])?></strong> · № <?=$uid?></p>
<?php if($linked):?>
<p class="good" data-linked="hsid"><?=hsIdHtml('account.linked')?></p>
<a class="button" id="cabinet" href="/cabinet"><?=hsIdHtml('account.open')?></a>
<footer><a id="hsid-projects" href="<?=hsIdEsc(hsIdOrigin())?>/projects"><?=hsIdHtml('account.projects')?></a></footer>
<?php if($user['uPass']===HSID_ONLY)hsIdBackupForm($user);?>
<details><summary><?=hsIdHtml('account.unlink')?></summary><p><?=hsIdHtml('account.unlink_text')?></p>
<?php else:?>
<p><?=hsIdHtml('account.password_intro')?></p>
<?php endif;?>
<form method="post" action="/hsid/index.php"><?php hsIdField();?>
<input type="hidden" name="action" value="<?=$linked?'unlink':'link'?>">
<label><?=hsIdHtml('account.password')?><input type="password" name="password" autocomplete="current-password" maxlength="512" required></label>
<?php if(!empty($user['aGA'])):?><label><?=hsIdHtml('account.code')?><input type="text" name="GA" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required></label><?php endif;?>
<?php if(!$linked):?>
<label class="check"><input type="checkbox" name="consent" value="1" required><?=hsIdHtml('account.consent')?></label>
<button id="hsid-link"><?=hsIdHtml('account.continue')?></button>
<?php else:?>
<label class="check"><input type="checkbox" name="remove" value="1" required><?=hsIdHtml('account.confirm_unlink')?></label>
<button id="hsid-unlink"><?=hsIdHtml('account.unlink')?></button>
<?php endif;?></form>
<?php if($linked):?></details><?php else:?><footer><a id="cabinet" href="/cabinet"><?=hsIdHtml('account.back')?></a></footer><?php endif;?>
<form method="post"><?php hsIdField();?><input type="hidden" name="action" value="end">
<button name="end" class="small"><?=hsIdHtml('account.logout')?></button></form>
<?php hsIdEnd();
