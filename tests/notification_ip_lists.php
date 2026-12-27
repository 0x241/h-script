<?php
namespace { if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } }
namespace HScript\Payment {
    function dns_get_record(string $host, int $type): array { return $GLOBALS['ipWire']['dns'] ?? [['ip'=>'93.184.216.34']]; }
    function curl_init(): object { return (object)['options'=>[]]; }
    function curl_setopt_array(object $h, array $options): bool { $h->options=$options; $GLOBALS['ipWire']['options']=$options; return true; }
    function curl_exec(object $h): bool {
        $GLOBALS['ipWire']['calls']++;
        $body=$GLOBALS['ipWire']['body'] ?? '{"error":false,"data":{"ips":["8.8.8.8","2606:4700:4700::1111"]}}';
        return $h->options[CURLOPT_WRITEFUNCTION]($h,$body)===strlen($body);
    }
    function curl_errno(object $h): int { return $GLOBALS['ipWire']['errno'] ?? 0; }
    function curl_getinfo(object $h, int $key): mixed {
        return $key===CURLINFO_RESPONSE_CODE ? ($GLOBALS['ipWire']['status'] ?? 200) : ($GLOBALS['ipWire']['type'] ?? 'application/json');
    }
    function curl_close(object $h): void {}
}
namespace {
    require dirname(__DIR__).'/vendor/autoload.php';
    use HScript\Payment\NotificationIpLists;
    $count=0;
    function check(bool $ok): void { global $count; $count++; if(!$ok)throw new RuntimeException('IP list regression '.$count); }
    function rejects(callable $f): void { try{$f();}catch(Throwable){check(true);return;}check(false); }
    $json=static fn($ips)=>json_encode(['error'=>false,'message'=>'Ok','data'=>['ips'=>$ips]],JSON_THROW_ON_ERROR);
    check(NotificationIpLists::decode($json(['8.8.8.8','8.8.8.8']),'json')===['8.8.8.8']);
    check(NotificationIpLists::decode("8.8.8.8\r\n2606:4700:4700:0:0:0:0:1111\n",'text')===['8.8.8.8','2606:4700:4700::1111']);
    foreach(['<html>8.8.8.8</html>','<?php echo 1;',str_repeat('x',8193),'',"8.8.8.8\n\n1.1.1.1",'8.8.8.8/0','https://8.8.8.8','8.8.8.8:443','0.0.0.0','127.0.0.1','10.1.2.3','169.254.169.254','100.64.0.1','::1','fc00::1','fe80::1'] as $body)
        rejects(fn()=>NotificationIpLists::decode($body,'text'));
    foreach(['[]','{}','{"error":true,"data":{"ips":["8.8.8.8"]}}','{"error":true,"error":false,"data":{"ips":["8.8.8.8"]}}',$json([]),$json([123]),$json(['8.8.8.8',null]),$json(array_fill(0,65,'8.8.8.8'))] as $body)
        rejects(fn()=>NotificationIpLists::decode($body,'json'));
    $dir=sys_get_temp_dir().'/notification-test-'.bin2hex(random_bytes(8)); mkdir($dir,0700);
    $file=$dir.'/notification-ips.json';
    $seed=static function(int $age) use($file):void {
        file_put_contents($file,json_encode(['format'=>1,'providers'=>['PAYKASSA'=>['verified_at'=>time()-$age,'attempted_at'=>time()-600,'ips'=>['8.8.8.8']]]]));
    };
    try {
        $GLOBALS['ipWire']=['calls'=>0]; $lists=new NotificationIpLists($dir);
        check($lists->addresses('PAYKASSA')===['8.8.8.8','2606:4700:4700::1111']);
        $opts=$GLOBALS['ipWire']['options'];
        check($opts[CURLOPT_FOLLOWLOCATION]===false && $opts[CURLOPT_SSL_VERIFYPEER]===true && $opts[CURLOPT_SSL_VERIFYHOST]===2);
        check($opts[CURLOPT_PROXY]==='' && $opts[CURLOPT_RESOLVE]===['paykassa.pro:443:93.184.216.34']);
        check($lists->allows('PAYKASSA',['REMOTE_ADDR'=>'8.8.8.8']));
        check($lists->allows('PAYKASSA',['REMOTE_ADDR'=>'::ffff:8.8.8.8']));
        check(!$lists->allows('PAYKASSA',['REMOTE_ADDR'=>'1.1.1.1','HTTP_CF_CONNECTING_IP'=>'8.8.8.8','HTTP_X_FORWARDED_FOR'=>'8.8.8.8']));
        check($GLOBALS['ipWire']['calls']===1);
        putenv('TRUSTED_PROXY_CIDRS=192.168.7.1/32');
        check($lists->allows('PAYKASSA',['REMOTE_ADDR'=>'192.168.7.1','HTTP_X_FORWARDED_FOR'=>'8.8.8.8']));
        check(!$lists->allows('PAYKASSA',['REMOTE_ADDR'=>'192.168.7.1','HTTP_CF_CONNECTING_IP'=>'8.8.8.8','HTTP_X_REAL_IP'=>'8.8.8.8']));
        check(!$lists->allows('PAYKASSA',['REMOTE_ADDR'=>'192.168.7.1','HTTP_X_FORWARDED_FOR'=>'garbage,8.8.8.8']));
        check(!$lists->allows('PAYKASSA',['REMOTE_ADDR'=>'192.168.7.1','HTTP_X_FORWARDED_FOR'=>str_repeat('8.8.8.8,',20).'8.8.8.8']));
        putenv('TRUSTED_PROXY_CIDRS');
        rejects(fn()=>$lists->addresses('UNKNOWN'));
        // Invalid refresh retains the last good list and cannot reset its age.
        foreach([['body'=>'<html>maintenance</html>'],['body'=>str_repeat('x',8193)],['status'=>302],['status'=>500],['type'=>'text/html'],['errno'=>60]] as $failure) {
            $seed(22000);$GLOBALS['ipWire']=['calls'=>0]+$failure;
            check($lists->addresses('PAYKASSA')===['8.8.8.8']);
            $saved=json_decode(file_get_contents($file),true);
            check($saved['providers']['PAYKASSA']['verified_at']<=time()-22000);
            $calls=$GLOBALS['ipWire']['calls'];$lists->addresses('PAYKASSA');check($GLOBALS['ipWire']['calls']===$calls);
        }
        $seed(90000);$GLOBALS['ipWire']=['calls'=>0,'status'=>500];rejects(fn()=>$lists->addresses('PAYKASSA'));
        unlink($file);$GLOBALS['ipWire']=['calls'=>0,'dns'=>[['ip'=>'127.0.0.1']]];rejects(fn()=>$lists->addresses('PAYKASSA'));check($GLOBALS['ipWire']['calls']===0);
        $seed(22000);$lock=fopen($file.'.lock','c+b');flock($lock,LOCK_EX);$GLOBALS['ipWire']=['calls'=>0];
        check($lists->addresses('PAYKASSA')===['8.8.8.8']);check($GLOBALS['ipWire']['calls']===0);flock($lock,LOCK_UN);fclose($lock);
        unlink($file);symlink($file.'.target',$file);rejects(fn()=>$lists->addresses('PAYKASSA'));
    } finally { foreach(glob($dir.'/*') as $path)unlink($path);rmdir($dir); }
    echo "Notification IP lists: $count checks passed.\n";
}
