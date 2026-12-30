<?php
declare(strict_types=1);
if (isset($_GET['proof'])) {
    require_once __DIR__.'/pair.php';
    hsIdPairProof();
}
if (isset($_GET['pair']) || isset($_GET['code']) || isset($_GET['cancel'])) {
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
    // Native authentication may redirect to login. Never copy the code there.
    $pairQuery = $_GET;
    $_GS['uri'] = 'hsid/open.php';
    $_SERVER['REQUEST_URI'] = '/hsid/open.php';
    $_SERVER['QUERY_STRING'] = '';
    $_GET = $_REQUEST = [];
    $_auth = 99;
    require_once 'module/auth.php';
    require_once __DIR__.'/pair.php';
    hsIdPairReturn($pairQuery);
}
require_once __DIR__.'/shared.php';
if($_SERVER['REQUEST_METHOD']!=='GET')hsIdError(405,hsIdText('error.open'));
hsIdReady();
if(_uid())hsIdUser(_uid());
hsIdStart('open');
