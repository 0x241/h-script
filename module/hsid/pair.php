<?php
declare(strict_types=1);

use HScript\Cache\CatalogCache;
use HScript\Http\ContentSecurityPolicy;
use HScript\Security\SessionCsrf;

require_once __DIR__.'/client.php';
require_once __DIR__.'/storage.php';
require_once __DIR__.'/schema.php';
require_once __DIR__.'/text.php';

const HSID_SETTINGS = '/admin/account/setup#hsid-settings';

function hsIdReservedDomain(string $host): bool
{
    return preg_match('/(?:\A|\.)h-script\.com\z/', $host) === 1;
}

function hsIdPairOrigin(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $canonical = strtolower((string)(getenv('APP_DOMAIN') ?: ($_SERVER['SERVER_NAME'] ?? '')));
    if (!HsIdStorage::automatic() || !hsIsHttpsRequest()
        || $host !== $canonical || str_contains($host, ':') || !HsIdTransport::validOrigin('https://'.$host)
        || strlen($host) > 253 || hsIdReservedDomain($host) || preg_match('/\.(?:arpa|onion|alt|lan|corp|home|[a-z])\z/', $host))
        throw new HsIdRemoteError(403);
    return 'https://'.$host;
}

function hsIdPairHex(mixed $v): bool
{
    return is_string($v) && preg_match('/\A[0-9a-f]{64}\z/', $v) === 1;
}

function hsIdPairBrowser(): string
{
    global $_user, $_GS;
    if (!empty($_GS['demo']) || !empty($_SESSION['_impersonator_uid']) || empty($_user['uID'])
        || (int)$_user['uLevel'] !== 99 || (int)$_user['uState'] !== 1 || !session_id()) throw new HsIdRemoteError(403);
    return hash('sha256', session_id()."\n".$_user['uID']."\n".SessionCsrf::token());
}

function hsIdPairPending(mixed $request, bool $checkBrowser): array
{
    $origin = hsIdPairOrigin();
    if (!hsIdPairHex($request) || file_exists(HsIdStorage::configFile())) throw new HsIdRemoteError(403);
    $p = HsIdStorage::pending();
    if (($p['expires'] ?? 0) <= time() || $p['origin'] !== $origin || !hash_equals($p['request'], $request)
        || ($checkBrowser && !hash_equals($p['browser'], hsIdPairBrowser()))) throw new HsIdRemoteError(403);
    return $p;
}

// Deliberately before module/auth.php. Hub needs neither a cookie nor a PHP session.
function hsIdPairProof(): never
{
    header('Cache-Control: private, no-store');
    header('Content-Type: application/json');
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || count($_GET) !== 1 || !hsIdPairHex($_GET['proof'] ?? null)
            || ($_SERVER['QUERY_STRING'] ?? '') !== 'proof='.$_GET['proof']) throw new HsIdRemoteError(403);
        $p = hsIdPairPending($_GET['proof'], false);
        $proof = hash('sha256', "hsid-pair-v1\n".$p['origin']."\n".$p['request']."\n".hash('sha256', $p['secret']));
        echo json_encode(['proof'=>$proof]);
    } catch (Throwable) {
        http_response_code(404);
        echo '{}';
    }
    exit;
}

function hsIdPairPage(string $title, ?string $destination = null): string
{
    $nonce = ContentSecurityPolicy::nonce();
    // Firefox may request the site icon even for a transient HTML form.
    $icon = hsIdPairOrigin().'/favicon.ico';
    header('Cache-Control: private, no-store');
    header('Content-Type: text/html; charset=UTF-8');
    header('Referrer-Policy: '.($destination ? 'no-referrer' : 'origin'));
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; img-src $icon; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'");
    echo '<!doctype html><html lang="'.htmlspecialchars(\HScript\Template\View::getLang(), ENT_QUOTES).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    if ($destination) echo '<meta http-equiv="refresh" content="0;url='.$destination.'">';
    echo '<title>H-Script ID</title><link rel="stylesheet" nonce="'.$nonce.'" href="/static/css/hsid.css"><body class="hsid-pair">';
    echo '<h1>'.$title.'</h1>';
    return $nonce;
}

function hsIdPairRequest(HsIdStorage $storage, string $origin, string $browser, #[SensitiveParameter] ?array $prior): string
{
    // A previous exchange may have succeeded remotely while its response was lost.
    // Keep that key for the same origin; always require a fresh request and approval.
    $retry = !empty($prior['exchanged']);
    $secret = $retry ? $prior['secret'] : bin2hex(random_bytes(32));
    $request = bin2hex(random_bytes(32));
    $storage->write(compact('request', 'origin', 'secret', 'browser') + ['expires'=>time()+600, 'exchanged'=>$retry]);
    unset($_SESSION['hsid_return']);
    return 'https://hub.h-script.com/connect/id?'.http_build_query([
        'request'=>$request, 'origin'=>$origin, 'verifier'=>hash('sha256', $secret),
    ], '', '&', PHP_QUERY_RFC3986);
}

function hsIdPairBegin(PDO $pdo): never
{
    global $catalogCache;
    $origin = hsIdPairOrigin();
    $browser = hsIdPairBrowser();
    $storage = new HsIdStorage();
    $prior = HsIdStorage::pending();
    if ($prior && ($prior['origin'] !== $origin || ($prior['expires'] > time() && $prior['browser'] !== $browser))) {
        throw new HsIdRemoteError(409);
    }
    if (!function_exists('curl_init') || !function_exists('link')) throw new HsIdRemoteError();
    [, $flags] = hsIdSchema($pdo, true);
    $catalogCache->invalidate(CatalogCache::CONFIG);
    if (array_filter($flags) || $pdo->query('SELECT 1 FROM HsIdLink LIMIT 1')->fetchColumn()) throw new HsIdRemoteError(409);
    $url = hsIdPairRequest($storage, $origin, $browser, $prior);
    // A cross-site 303 directly from the native form is blocked by HS form-action 'self'.
    $href = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    hsIdPairPage(hsIdHtml('pair.start'), $href);
    echo '<a id="hsid-hub" rel="noreferrer" href="'.$href.'">'.hsIdHtml('pair.hub').'</a></html>';
    exit;
}

// GET only prepares a transient, session-bound form. No approval, cancellation,
// provider call or file write until the authenticated same-origin POST.
function hsIdPairReturn(#[SensitiveParameter] array $query): never
{
    try {
        $p = hsIdPairPending($query['pair'] ?? null, true);
        if (count($query) !== 2 || (!(hsIdPairHex($query['code'] ?? null)) && ($query['cancel'] ?? '') !== '1'))
            throw new HsIdRemoteError(403);
        $ticket = bin2hex(random_bytes(32));
        $_SESSION['hsid_return'] = ['request'=>$p['request'], 'ticket'=>$ticket,
            'code'=>$query['code'] ?? null, 'expires'=>time()+90, 'show'=>true];
        // This technical callback has script-src 'none'. Keep the code server-side
        // and submit from the authenticated route with its own request nonce.
        header('Referrer-Policy: no-referrer');
        header('Location: /admin/hsid', true, 303);
    } catch (Throwable) {
        http_response_code(403);
        echo '<a href="'.HSID_SETTINGS.'">H-Script ID</a>';
    }
    exit;
}

function hsIdPairForm(): never
{
    try {
        $form = $_SESSION['hsid_return'];
        unset($_SESSION['hsid_return']['show']);
        if (($form['expires'] ?? 0) <= time() || !hsIdPairHex($form['ticket'] ?? null)) throw new HsIdRemoteError(403);
        $p = hsIdPairPending($form['request'] ?? null, true);
        $ticket = $form['ticket'];
        $nonce = hsIdPairPage(hsIdHtml('pair.return'));
        echo '<form id="hsid-finish" method="post" action="/admin/hsid">';
        foreach (['apply'=>'finish', 'pair'=>$p['request'], 'ticket'=>$ticket, 'session_csrf'=>SessionCsrf::token()] as $name=>$value)
            echo '<input type="hidden" name="'.$name.'" value="'.$value.'">';
        echo '<button type="submit">'.hsIdHtml('pair.continue').'</button></form>';
        echo '<script nonce="'.$nonce.'">document.getElementById("hsid-finish").submit()</script></html>';
    } catch (Throwable) {
        http_response_code(403);
        echo '<a href="'.HSID_SETTINGS.'">H-Script ID</a>';
    }
    exit;
}

function hsIdPairFinish(): void
{
    $storage = new HsIdStorage();
    $p = hsIdPairPending($_POST['pair'] ?? null, true);
    $form = $_SESSION['hsid_return'] ?? [];
    if (($form['expires'] ?? 0) <= time() || $form['request'] !== $p['request']
        || !hsIdPairHex($_POST['ticket'] ?? null) || !hash_equals($form['ticket'], $_POST['ticket'])) throw new HsIdRemoteError(403);
    unset($_SESSION['hsid_return']);
    // Consume the local request even if the response never reaches this server.
    $p['expires'] = 0;
    if ($form['code'] === null) {
        if ($p['exchanged']) $storage->write($p);
        else $storage->clear();
        $_SESSION['hsid_notice'] = 'cancel';
        header('Location: '.HSID_SETTINGS, true, 303);
        exit;
    }
    $p['exchanged'] = true;
    $storage->write($p);
    $result = HsIdTransport::finish(['request'=>$p['request'], 'code'=>$form['code'],
        'secret'=>$p['secret'], 'origin'=>$p['origin']]);
    if (($result['ok'] ?? null) !== true || ($result['projectOrigin'] ?? null) !== $p['origin']
        || !is_string($result['clientId'] ?? null) || !preg_match('/\Ahs-s[0-9a-f]{32}\z/', $result['clientId']))
        throw new HsIdRemoteError();
    $storage->write(['endpoint'=>'https://id.h-script.com/v1/hs/dispatch', 'origin'=>'https://id.h-script.com',
        'projectOrigin'=>$p['origin'], 'clientId'=>$result['clientId'], 'secret'=>$p['secret']], true);
    $storage->clear();
}
