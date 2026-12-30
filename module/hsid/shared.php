<?php
declare(strict_types=1);
use HScript\Http\ApiRateLimiter;
use HScript\Http\ContentSecurityPolicy;
use HScript\Security\SessionCsrf;

require_once 'module/auth.php';
require_once __DIR__.'/passwordless.php';
require_once __DIR__.'/client.php';
require_once __DIR__.'/text.php';
if (!isset($_cfg['HSID_Enabled']) || !HsIdTransport::matchesProject()) {
    http_response_code(404);
    exit;
}
useLib('account/login');
header('Cache-Control: no-store, private');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex');
$hsDb=$db->link;
$hsDb->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);

function hsIdEsc(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hsIdBack():never{header('Location: /hsid/index.php',true,303);exit;}
function hsIdPage(string $title,?string $redirect=null):void{
    // The stock style-src-elem allows same-origin CSS, but no inline style blocks.
    $style=ContentSecurityPolicy::nonce();
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; style-src 'nonce-$style'; img-src 'self'");
    ?>
<!doctype html><html lang="<?=hsIdEsc(\HScript\Template\View::getLang())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<?php if($redirect!==null):?><meta name="referrer" content="no-referrer"><meta http-equiv="refresh" content="0;url=<?=hsIdEsc($redirect)?>"><?php endif;?>
<title><?=hsIdEsc($title)?> · H-Script</title>
<link rel="stylesheet" nonce="<?=$style?>" href="/static/css/hsid.css">
<header><img src="/favicon.svg" alt="">H-Script</header><main><h1><?=hsIdEsc($title)?></h1>
    <?php
}
function hsIdEnd():never{echo '</main></html>';exit;}
function hsIdError(int $status,string $msg):never{
    global $hsDb;
    if($hsDb->inTransaction())$hsDb->rollBack();
    http_response_code($status);
    hsIdPage(hsIdText('enter.check'));
    echo '<p id="reason">'.hsIdEsc($msg).'</p><a href="/login">'.hsIdHtml('enter.back').'</a>';
    hsIdEnd();
}
function hsIdField():void{
    echo '<input type="hidden" name="session_csrf" value="'.hsIdEsc(SessionCsrf::token()).'">';
}
function hsIdLimit(string $key,int $max=8):void{
    global $db,$_GS;
    if (!(new ApiRateLimiter($db,$max))->consume('hsid.'.$key,(string)($_GS['client_ip']??''))['allowed'])
        hsIdError(429,hsIdText('error.limited'));
}
function hsIdEnabled():bool{
    global $hsDb;
    return (int)$hsDb->query("SELECT Val FROM Cfg WHERE Module='HSID' AND Prop='Enabled'")->fetchColumn()===1;
}
function hsIdReady():void{
    global $_cfg;
    if(!empty($_cfg['Sec_LockSite'])||!empty($_cfg['Sys_LockSite']))hsIdError(403,hsIdText('error.locked'));
    if(!hsIdEnabled())hsIdError(403,hsIdText('error.local_only'));
}
function hsIdUser(int $id):array{
    if($id<1||!empty($_SESSION['_impersonator_uid']))hsIdError(403,hsIdText('error.local_required'));
    $row=opReadUser($id);
    if(!$row||(int)$row['uState']!==1||(int)$row['uLevel']!==1)hsIdError(403,hsIdText('error.unavailable'));
    return $row;
}
function hsIdRecheck(int $id):array{
    $row=hsIdUser($id);
    hsIdLimit('recheck');
    $password=$_POST['password']??null;
    if(!is_string($password)||strlen($password)>512||opLoginPrepare($row['uLogin'],$password,$_POST['GA']??'')!==$id)
        hsIdError(403,hsIdText('error.recheck'));
    return $row;
}
function hsIdFind(string $hash):int{
    global $hsDb;
    $q=$hsDb->prepare('SELECT uid FROM HsIdLink WHERE subjectHash=?');
    $q->execute([$hash]);
    return (int)$q->fetchColumn();
}
function hsIdLocal(int $uid):string{
    global $hsDb;
    $q=$hsDb->prepare('SELECT subjectHash FROM HsIdLink WHERE uid=?');
    $q->execute([$uid]);
    return (string)$q->fetchColumn();
}
function hsIdCall(array $request):array{
    try{return hsIdRemote($request);}
    catch(HsIdRemoteError $e){
        if($e->getCode()===403)hsIdError(403,hsIdText('error.denied'));
        hsIdError(503,hsIdText('error.remote'));
    }
}
function hsIdStart(string $mode,?array $user=null,array $extra=[]):never{
    hsIdReady();hsIdLimit('start',25);
    $uid=_uid();
    $wireMode=in_array($mode,['signup','backup'],true)?'link':$mode;
    if(!in_array($wireMode,['login','link','open'],true) || ($wireMode==='link')!==($user!==null)
       || (in_array($mode,['login','signup'],true)&&$uid>0) || (in_array($mode,['link','backup'],true)&&!$uid))
        hsIdError(409,hsIdText('error.sign_out'));
    unset($_SESSION['hsid_backup'],$_SESSION['hsid_signup_proof'],$_SESSION['hsid_tx']);
    $request=['action'=>'start','mode'=>$wireMode];
    if($user)$request['alias']=$user['uLogin'];
    $res=hsIdCall($request);
    if(!is_string($res['state']??null)||!preg_match('/\A[a-zA-Z0-9_-]{20,256}\z/',$res['state'])
       ||!is_string($res['url']??null)||!str_starts_with($res['url'],hsIdOrigin().'/auth?')||preg_match('~[\x00-\x20#]~',$res['url']))
       hsIdError(503,hsIdText('error.invalid_url'));
    unset($_SESSION['hsid_factor']);
    $_SESSION['hsid_tx']=['state'=>$res['state'],'uid'=>$uid,'mode'=>$mode,'extra'=>$extra,'expires'=>time()+300];
    if($_SERVER['REQUEST_METHOD']==='POST'){
        hsIdPage(hsIdText('enter.redirect'),$res['url']);
        echo '<a class="button" rel="noreferrer" id="hsid-continue" href="'.hsIdEsc($res['url']).'">'.hsIdHtml('enter.continue').'</a>';
        hsIdEnd();
    }
    header('Location: '.$res['url'],true,303);exit;
}
function hsIdValidReceipt(mixed $receipt):bool{
    return is_string($receipt)&&preg_match('/\A[0-9a-f]{64}\z/',$receipt)===1;
}
function hsIdConfirm(string $hash,string $receipt,array $row):void{
    $r=hsIdCall(['action'=>'confirm','hash'=>$hash,'receipt'=>$receipt,'alias'=>$row['uLogin']]);
    if(($r['ok']??null)!==true)hsIdError(403,hsIdText('error.unconfirmed'));
}
function hsIdLogin(int $id,string $hash,string $receipt,bool $factor=false):never{
    hsIdReady();
    if(_uid()||!$id||hsIdFind($hash)!==$id)hsIdError(409,hsIdText('error.account_changed'));
    $row=hsIdUser($id);
    if(!empty($row['aGA'])&&!$factor){
        $_SESSION['hsid_factor']=['uid'=>$id,'hash'=>$hash,'receipt'=>$receipt,'expires'=>time()+100];
        hsIdBack();
    }
    hsIdConfirm($hash,$receipt,$row);
    if(!hsIdEnabled()||hsIdFind($hash)!==$id)hsIdError(403,hsIdText('error.revoked'));
    opLogin($id,moduleToLink('cabinet'));
    hsIdError(403,hsIdText('error.restrictions'));
}
