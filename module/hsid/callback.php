<?php
declare(strict_types=1);
require_once __DIR__.'/shared.php';
require_once __DIR__.'/state.php';
header('Referrer-Policy: no-referrer');
hsIdReady();
$t = hsIdConsumeState($_GET['state'] ?? null, _uid());
if (!$t)
    hsIdError(403,hsIdText('error.expired'));
$answer=hsIdCall(['action'=>'finish','state'=>$t['state'],'query'=>$_SERVER['QUERY_STRING']]);
if(($answer['cancelled']??false)===true){
    http_response_code(200);
    hsIdPage($t['mode']==='link'?hsIdText('account.cancelled'):hsIdText('enter.cancelled'));
    ?><p id="cancelled"><?=hsIdHtml('account.unchanged')?></p>
    <?php if($t['uid']):?>
    <a class="button" href="/cabinet"><?=hsIdHtml('account.back')?></a>
    <?php else:?>
    <a class="button" href="/login"><?=hsIdHtml('account.password_login')?></a>
    <?php endif;?>
    <footer><a href="<?=hsIdEsc(hsIdOrigin())?>/projects"><?=hsIdHtml('account.projects')?></a></footer>
    <?php hsIdEnd();
}
$hash=$answer['hash']??'';
$receipt=$answer['receipt']??null;
if(!is_string($hash)||!preg_match('/\A[0-9a-f]{64}\z/',$hash)||!hsIdValidReceipt($receipt))
    hsIdError(403,hsIdText('error.verification'));
hsIdReady();
if($t['mode']==='signup')hsIdSignupFinish($t,$hash,$receipt);
if($t['mode']==='backup')hsIdBackupFinish($t,$hash,$receipt);
if($t['mode']==='link'){
    $uid=$t['uid'];
    $user=hsIdUser($uid);
    $hsDb->beginTransaction();
    try {
        $hsDb->prepare('INSERT INTO HsIdLink(subjectHash,uid) VALUES(?,?)')->execute([$hash,$uid]);
        hsIdConfirm($hash,$receipt,$user);
        if(!hsIdEnabled())hsIdError(403,hsIdText('error.disabled'));
        $hsDb->commit();
    }catch(PDOException $e){
        if($hsDb->inTransaction())$hsDb->rollBack();
        if($e->getCode()==='23000')hsIdError(409,hsIdText('error.conflict'));
        hsIdError(503,hsIdText('error.link_failed'));
    }
    hsIdBack();
}
$id=hsIdFind($hash);
if($t['mode']==='open'&&$t['uid']){
    $current=hsIdUser($t['uid']);
    if($id!==$t['uid']){
        http_response_code(409);
        hsIdPage(hsIdText('account.conflict'));
        ?><p id="reason"><?=hsIdHtml('account.current')?> <strong><?=hsIdEsc($current['uLogin'])?></strong><?=hsIdHtml('account.conflict_text')?></p>
        <a href="/cabinet"><?=hsIdHtml('account.stay')?></a>
        <form method="post" action="/hsid/index.php"><?php hsIdField();?>
        <input type="hidden" name="action" value="end"><button id="hsid-conflict-logout"><?=hsIdHtml('account.logout')?></button></form>
        <footer><a href="<?=hsIdEsc(hsIdOrigin())?>/projects"><?=hsIdHtml('account.projects')?></a></footer>
        <?php hsIdEnd();
    }
    hsIdConfirm($hash,$receipt,$current);
    if(!hsIdEnabled()||hsIdFind($hash)!==$id)hsIdError(403,hsIdText('error.revoked'));
    header('Location: /cabinet',true,303);exit;
}
if(!$id){
    // A login receipt never creates a link. Signup requires a second explicit confirmation.
    if($t['mode']==='login'&&($_SESSION['hsid_register_start']??0)>time()&&hsIdCanSignup($_cfg)){
        $_SESSION['hsid_signup_proof']=['hash'=>$hash,'expires'=>time()+900,'nonce'=>bin2hex(random_bytes(24))];
    }
    if($t['mode']==='open')hsIdError(403,hsIdText('error.unlinked'));
    $_SESSION['hsid_unlinked']=time()+300;
    hsIdBack();
}
hsIdLogin($id,$hash,$receipt);
