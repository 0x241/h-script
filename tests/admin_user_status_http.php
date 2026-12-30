<?php

declare(strict_types=1);

use HScript\Database\Connection;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('H_SCRIPT_STATUS_TEST') !== '1' || getenv('APP_DOMAIN') !== 'fixture.invalid'
    || getenv('DB_HOST') !== 'database:3306' || getenv('DB_USER') !== 'fixture' || getenv('DB_NAME') !== 'fixture') exit(2);
require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/module/account/ga/class.GoogleAuthenticator.php';

function statusCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function requestPage(CurlHandle $client, string $path, ?array $post = null, int $expected = 200): string
{
    curl_setopt($client, CURLOPT_URL, 'http://fixture.invalid' . $path);
    if ($post === null) curl_setopt($client, CURLOPT_HTTPGET, true);
    else curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($post));
    $body = curl_exec($client);
    $code = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
    statusCheck(is_string($body) && $code === $expected, "$path returned $code, expected $expected");
    return $body;
}

// Read the actual successful controls, including the one-time certificate and submit button.
function readForm(CurlHandle $client, string $path, string $field = 'uMail', ?string $html = null): array
{
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . ($html ?? requestPage($client, $path)), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $form = $xpath->query("//form[.//*[@name='$field']]")->item(0);
    statusCheck($form !== null, "Missing $field form at $path");
    $data = [];
    foreach ($xpath->query('.//*[@name and not(@disabled)]', $form) as $node) {
        $name = $node->getAttribute('name');
        if ($node->tagName === 'select') {
            $option = $xpath->query('option[@selected]', $node)->item(0) ?? $node->firstElementChild;
            $data[$name] = $option->getAttribute('value');
        } elseif ($node->tagName === 'input') {
            if ($node->getAttribute('type') === 'checkbox' && !$node->hasAttribute('checked')) continue;
            $data[$name] = $node->getAttribute('value');
        } elseif ($node->tagName === 'button' && str_ends_with($name, '_btn')) {
            $data[$name] = '1';
        }
    }
    statusCheck(!empty($data['__Cert']), "Missing certificate at $path");
    return [$data, $xpath];
}

$db = new Connection();
statusCheck($db->open('database:3306', 'fixture', 'fixture', getenv('DB_PASSWORD')), 'Fixture DB unavailable');
foreach (['Account' => ['LoginCaptcha' => 0, 'RegMode' => 3], 'Sys' => ['NeedReConfig' => 0, 'AdminMail' => ''],
          'Sec' => ['IP' => 0, 'BFC' => 3, 'MinPIN' => 0, 'MinSQA' => 0]] as $module => $settings)
    foreach ($settings as $prop => $value)
        $db->replace('Cfg', ['Module' => $module, 'Prop' => $prop, 'Val' => $value]);

$password = 'synthetic-status-password';
$hash = hashPassword($password);
$legacy = '20240102123456';
$future = time() + 1800;
foreach (['ru' => 'd.m.Y H:i', 'en' => 'm/d/Y H:i'] as $lang => $format) {
    $other = $lang === 'ru' ? 'en' : 'ru';
    $text = json_decode(file_get_contents("lang/$lang.json"), true, 512, JSON_THROW_ON_ERROR);
    $login = "admin-$lang";
    $target = "legacy-$lang";
    foreach ([$login => 90, $target => 1] as $name => $level) {
        $id = $db->insert('Users', ['uLogin' => $name, 'uPass' => $hash, 'uMail' => "$name@fixture.invalid",
            'uLevel' => $level, 'uLang' => $level === 90 ? $lang : $other, 'uState' => $level === 90 ? 1 : 4,
            'uBTS' => $level === 90 ? 0 : $legacy]);
        $db->insert('AddInfo', ['auID' => $id, 'aName' => $name, 'aNeedReConfig' => 0, 'aTZ' => 180]);
    }
    $client = curl_init();
    curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15,
        CURLOPT_PROXY => '', CURLOPT_RESOLVE => ['fixture.invalid:80:127.0.0.1'], CURLOPT_HTTPHEADER => ["Accept-Language: $lang"]]);
    $registration = requestPage($client, '/registration');
    statusCheck(str_contains($registration, $text['auth.register.closed.text'])
        && !str_contains($registration, 'name="register_frm"') && !str_contains($registration, 'name="Invite"'), "Closed invite mode $lang");

    $ga = new GoogleAuthenticator();
    $secret = $ga->generateSecret();
    $member = "member-$lang";
    $memberId = $db->insert('Users', ['uLogin' => $member, 'uPass' => $hash, 'uMail' => "$member@fixture.invalid",
        'uLevel' => 1, 'uLang' => $lang, 'uState' => 1]);
    $db->insert('AddInfo', ['auID' => $memberId, 'aName' => $member, 'aGA' => $secret, 'aNeedReConfig' => 0]);
    $route = 'account?tab=security&label=A%2BB+C';
    $loginPath = '/login?url=' . rawurlencode($route);
    [$form] = readForm($client, $loginPath, 'Login');
    statusCheck($form['URL'] === $route && !isset($form['GA']) && $form['Pass'] === '', "Login controls $lang");
    $credentials = ['Login' => $member, 'Pass' => $password, 'Remember' => '1'];
    requestPage($client, '/login', ['__Cert' => 'invalid'] + $credentials + $form, 403);
    $wrong = requestPage($client, '/login', ['Pass' => 'wrong', 'GA' => $ga->getCode($secret)] + $credentials + $form);
    statusCheck(!str_contains($wrong, 'name="GA"') && str_contains($wrong, 'name="Pass"'), "Wrong password $lang");
    $secondPath = '/login?step=2fa';
    $guest = requestPage($client, $secondPath);
    statusCheck(!str_contains($guest, 'name="GA"') && str_contains($guest, 'name="Pass"'), "Unbound code page $lang");
    $begin = static function () use ($client, $credentials, $loginPath, $secondPath, $lang) {
        requestPage($client, '/login', $credentials + readForm($client, $loginPath, 'Login')[0], 302);
        statusCheck(curl_getinfo($client, CURLINFO_REDIRECT_URL) === "http://fixture.invalid$secondPath", "Second factor destination $lang");
        return requestPage($client, $secondPath);
    };
    $challenge = $begin();
    [$initial] = readForm($client, '/login', 'GA', $challenge);
    $challenge = requestPage($client, $secondPath);
    [$second] = readForm($client, '/login', 'GA', $challenge);
    statusCheck($initial['__Cert'] !== $second['__Cert'], "Refresh issues a new certificate $lang");
    statusCheck($second['GA'] === '' && !array_intersect(['Login', 'Pass', 'Remember', 'URL'], array_keys($second))
        && str_contains($challenge, $text['account.ga.code']) && !str_contains($challenge, $password), "Code controls $lang");
    $cancel = readForm($client, '/login', 'login_cancel_frm_btn', $challenge)[0];
    requestPage($client, '/login', ['__Cert' => $second['__Cert']] + $cancel, 403);
    requestPage($client, '/login', $cancel, 303);
    $restart = '/login?step=restart';
    statusCheck(curl_getinfo($client, CURLINFO_REDIRECT_URL) === "http://fixture.invalid$restart", "Cancel redirect $lang");
    foreach (['cancel','reload'] as $event) {
        $cancelled = requestPage($client, $restart);
        statusCheck(readForm($client, $restart, 'Login', $cancelled)[0]['URL'] === $route &&
            !str_contains($cancelled, 'name="GA"'), "Cancel $event $lang");
    }
    requestPage($client, '/login', $second, 403);
    requestPage($client, '/login', $initial, 403);
    statusCheck(!str_contains(requestPage($client, $secondPath), 'name="GA"'), "Cancelled form refreshed $lang");
    $second = readForm($client, '/login', 'GA', $begin())[0];
    statusCheck((int)$db->fetch1($db->select('Users', 'uBFC', 'uID=?d', [$memberId])) === 1, 'Only wrong password counted');
    requestPage($client, '/login', ['__Cert' => 'invalid'] + $second, 403);
    $retryPage = static function (array $posted) use ($client, $secondPath, $text, $lang): string {
        requestPage($client, '/login', $posted, 303);
        statusCheck(curl_getinfo($client, CURLINFO_REDIRECT_URL) === "http://fixture.invalid$secondPath", "Retry GET destination $lang");
        $first = requestPage($client, $secondPath);
        $again = requestPage($client, $secondPath);
        foreach ([$first, $again] as $html) {
            statusCheck(str_contains($html, $text['auth.error.ga_wrong'])
                && !str_contains($html, 'name="Pass"') && readForm($client, $secondPath, 'GA', $html)[0]['GA'] === '',
                "Retry reload lost error or retained code $lang");
        }
        return $again;
    };
    $padded = $retryPage(['GA' => ' ' . $ga->getCode($secret)] + $second);
    statusCheck((int)$db->fetch1($db->select('Users', 'uBFC', 'uID=?d', [$memberId])) === 2, "Reload charged retry $lang");
    requestPage($client, '/login', $second, 403);
    $form = readForm($client, '/login', 'GA', $padded)[0];
    $code = $ga->getCode($secret);
    requestPage($client, '/login', ['GA' => $code, 'URL' => 'other', 'Remember' => '0', 'Login' => $login] + $form, 302);
    statusCheck(curl_getinfo($client, CURLINFO_REDIRECT_URL) === "http://fixture.invalid/$route", "Login destination $lang");
    $sessions = array_values(array_filter(curl_getinfo($client, CURLINFO_COOKIELIST),
        static fn(string $cookie): bool => str_contains($cookie, "\tsess\t")));
    statusCheck(count($sessions) === 1 && str_starts_with(rawurldecode(explode("\t", $sessions[0])[6]), 'r:'), 'Remember cookie');
    curl_setopt($client, CURLOPT_COOKIELIST, 'ALL');
    curl_setopt($client, CURLOPT_COOKIELIST, $sessions[0]);
    requestPage($client, "/$route", null, 302);
    statusCheck(curl_getinfo($client, CURLINFO_REDIRECT_URL) === "http://fixture.invalid/$route", "Restored destination $lang");
    requestPage($client, "/$route");
    statusCheck((int)$db->fetch1($db->select('Users', 'uBFC', 'uID=?d', [$memberId])) === 0, 'Successful login cleared attempts');
    requestPage($client, $loginPath, null, 302);
    statusCheck(curl_getinfo($client, CURLINFO_REDIRECT_URL) === "http://fixture.invalid/$route", "Signed-in destination $lang");
    curl_setopt($client, CURLOPT_COOKIELIST, 'ALL');
    $replay = $retryPage(['GA' => $code] + readForm($client, '/login', 'GA', $begin())[0]);
    statusCheck(str_contains($replay, $text['auth.error.ga_wrong']), "Code reused with a new form certificate and session $lang");
    statusCheck((int)$db->fetch1($db->select('Users', 'uBFC', 'uID=?d', [$memberId])) === 1, "Replay counter $lang");

    [$data] = readForm($client, '/login', 'Login');
    requestPage($client, '/login', ['Login' => $login, 'Pass' => $password] + $data, 302);
    requestPage($client, '/admin/account/user/addinfo?id=1', null, 403);
    readForm($client, "/admin/account/user/addinfo?id=$memberId", 'aFailedLoginThreshold');

    $list = '/admin/account/users';
    [$filter, $dom] = readForm($client, $list, 'uState');
    $reserved = $text['user.status.reserve'];
    statusCheck($dom->evaluate('string(//select[@name="uState"]/option[@value="4"])') === $reserved, 'Missing filter');
    requestPage($client, $list, ['uState' => '4'] + $filter, 302);
    $rows = requestPage($client, $list);
    statusCheck(str_contains($rows, "$target@fixture.invalid") && !str_contains($rows, "$login@fixture.invalid")
        && substr_count($rows, $reserved) >= 2, "Reserved status list $lang");

    $edit = "/admin/account/user?id=$id";
    $row = fn() => $db->fetch1Row($db->select('Users', '*', 'uID=?d', [$id]));
    $save = fn(array $change, int $code = 302) => requestPage($client, $edit, $change + readForm($client, $edit)[0], $code);
    [$data, $dom] = readForm($client, $edit);
    statusCheck($data['uState'] === '4' && $data['uLang'] === $other
        && $dom->evaluate('string(//select[@name="uState"]/option[@selected])') === $reserved, 'Legacy selection');
    statusCheck($dom->evaluate('string(//input[@name="uBTS"]/@placeholder)') === $text['admin.users.deadline_hint'], 'Hint');
    $example = $dom->evaluate('string(//label[@for=//input[@name="uBTS"]/@id]/../small)');
    statusCheck(str_contains($example, gmdate($format, time() + 86400))
        || str_contains($example, gmdate($format, time() + 86340)), 'Expected tomorrow in UTC');
    requestPage($client, $edit, ['uGroup' => 'kept'] + $data, 302);
    $before = $row();
    statusCheck($before['uGroup'] === 'kept' && (int)$before['uState'] === 4 && (string)$before['uBTS'] === $legacy, 'Legacy save');
    $save(['__Cert' => 'invalid', 'uState' => '1'], 403);
    $save(['uLevel' => '90', 'uState' => '1'], 403);
    foreach ([null, '', ' 1', '01', '1x', ['1'], '9'] as $bad) {
        $error = $save(['uState' => $bad, 'uGroup' => 'wrong'], 200);
        statusCheck(str_contains($error, $text['admin.users.status_invalid']) && $row() === $before, 'Invalid status');
    }
    [$stale] = readForm($client, $edit);
    $save(['uState' => '1']);
    [$data, $dom] = readForm($client, $edit);
    statusCheck($data['uState'] === '1' && !$dom->query('//select[@name="uState"]/option[@value="4"]')->length, 'Transition');
    $before = $row();
    $error = requestPage($client, $edit, ['uGroup' => 'stale'] + $stale, 200);
    statusCheck(str_contains($error, $text['admin.users.status_invalid']) && $row() === $before, 'Stale assignment');

    $valid = gmdate($format, $future);
    $invalid = $lang === 'ru' ? '31.04.2099 10:00' : '04/31/2099 10:00';
    $wrongLocale = gmdate($lang === 'ru' ? 'm/d/Y H:i' : 'd.m.Y H:i', $future);
    foreach ([null, '', [$valid], $invalid, $wrongLocale, gmdate($format, time() - 600), gmdate($format),
        substr($valid, 0, 11) . '24:00', substr($valid, 0, 11) . '12:60', "$valid ", $valid . 'Z'] as $bad) {
        $error = $save(['uState' => '2', 'uBTS' => $bad, 'uGroup' => 'wrong'], 200);
        statusCheck(str_contains($error, $text['admin.users.deadline_invalid']) && $row() === $before, "Bad $lang deadline");
    }
    foreach ([$future, $future + 3600] as $until) {
        $input = gmdate($format, $until);
        $save(['uState' => '2', 'uBTS' => $input]);
        [$data] = readForm($client, $edit);
        statusCheck($data['uState'] === '2' && $data['uBTS'] === $input
            && (string)$row()['uBTS'] === gmdate('YmdHi00', $until), "UTC save/reopen $lang");
        $before = $row();
        $save(['uBTS' => ''], 200);
        statusCheck($row() === $before, 'Invalid renewal changed data');
    }
    foreach (['3', '0', '1'] as $status) {
        $save(['uState' => $status, 'uBTS' => '']);
        statusCheck(readForm($client, $edit)[0]['uState'] === $status && $row()['uBTS'] === $before['uBTS'], 'Ordinary status');
    }

    $add = '/admin/account/user?add';
    [$data] = readForm($client, $add);
    statusCheck(!isset($data['uState']) && !isset($data['uBTS']), 'Status fields on creation');
    $new = ['uLogin' => "new-$lang", 'uMail' => "new-$lang@fixture.invalid", 'uPass' => $password];
    $error = requestPage($client, $add, ['uState' => '4'] + $new + $data, 200);
    statusCheck(str_contains($error, $text['admin.users.status_invalid']) && !$db->count('Users', 'uLogin=?', [$new['uLogin']]), 'New 4');
    requestPage($client, $add, $new + readForm($client, $add)[0], 302);
    statusCheck($db->count('Users', 'uLogin=? and uState=0 and uLevel=1', [$new['uLogin']]) === 1, 'Registration defaults');
    echo "Admin user HTTP $lang passed.\n";
}
