<?php

declare(strict_types=1);

use HScript\Template\View;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'vendor/autoload.php';

function moduleToLink($module = ''): string { return $module; }
function checkForm(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$_SESSION = [];
$_cfg = ['UI__Langs'=>['ru','en'], 'Captcha_Service'=>'default', 'Account_LoginCaptcha'=>2,
    'Account_RegCaptcha'=>0, 'Account_RegMode'=>'3', 'Const_NoLogins'=>0, 'Ref_Word'=>'ref'];
require 'module/captcha/onstart.php';
View::initialize();
$twig = (new ReflectionProperty(View::class, 'environment'))->getValue();
$twig->setCache(false);
$route = 'account?tab=security&label=A%2BB+C';
foreach (['ru', 'en'] as $lang) {
    $_GS['lang'] = $lang;
    $text = View::translationReadBundledFile($lang);
    $context = ['_cfg'=>$_cfg, 'url'=>$route, 'current_lang'=>$lang, 'tpl_module'=>'account/login', '_GET'=>[]];
    foreach (['account/login/index.twig', 'account/login/box.twig'] as $template) {
        $_IN = ['Login'=>'fixture', 'Pass'=>'synthetic-password', 'GA'=>'012345'];
        $html = $twig->render($template, $context);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $form = $xpath->query('//form[@name="login_frm" and @method="post"]')->item(0);
        checkForm($form !== null, "Missing form $template");
        $field = static fn($name) => $xpath->query(".//input[@name='$name']", $form)->item(0);
        checkForm($field('Login') && !$field('GA') && !$field('GACode'), "Password step $template");
        checkForm($field('Pass')->getAttribute('type') === 'password' && $field('Pass')->getAttribute('value') === ''
            && $field('URL')->getAttribute('value') === $route && $field('Remember') !== null, "Login controls $template");
        checkForm(!str_contains($html, 'href="account/register"') && $field('__Capt') !== null, "Invite mode and captcha $template");
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['_capt']['login_frm'] = 'ABC123';
        $cert = $field('__Cert')->getAttribute('value');
        checkForm($cert !== '' && in_array($cert, $_SESSION['_cert']['login_frm'] ?? [], true), "Missing certificate $template");
        $_IN = $_POST = ['__Cert'=>$cert, '__Capt'=>'ABC123'];
        View::checkFormSecurity('login_frm');
        checkForm(!View::chkFormCert($cert, 'login_frm') && !isset($_SESSION['_capt']['login_frm']), "Single-use form controls $template");
        $adaptive = $context;
        $adaptive['_cfg']['Account_LoginCaptcha'] = 1;
        checkForm(str_contains($twig->render($template, $adaptive), 'name="__Capt"'), "Adaptive retry $template");
        resetCaptcha('login_frm');
        checkForm(!str_contains($twig->render($template, $adaptive), 'name="__Capt"'), "First adaptive visit $template");
    }
    foreach (['2fa', 'restart'] as $step) {
        $controlUrl = 'account/login?step=' . $step;
        $page = $twig->render('account/login/index.twig', ['login_control_url'=>$controlUrl, 'login_ga'=>$step === '2fa'] + $context);
        checkForm(substr_count($page, 'name="url" value="' . $controlUrl . '"') === 3, "Theme and language on $step $lang");
    }
    $second = ['login_ga'=>true] + $context;
    $html = $twig->render('account/login/index.twig', $second);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $ga = $xpath->query('//form[@name="login_ga_frm"]//input[@name="GA"]')->item(0);
    checkForm($ga && $ga->hasAttribute('required') && $ga->getAttribute('autocomplete') === 'one-time-code'
        && $ga->getAttribute('type') === 'text' && $ga->getAttribute('value') === '', "Required code $lang");
    checkForm(!$xpath->query('//input[@name="Login" or @name="Pass" or @name="__Capt"]')->length
        && str_contains($html, $text['account.ga.code']) && str_contains($html, $text['common.cancel']), "Code step $lang");
    $cert = $xpath->evaluate('string(//form[@name="login_ga_frm"]//input[@name="__Cert"]/@value)');
    checkForm(!View::chkFormCert($cert, 'login_frm') && !View::chkFormCert($cert, 'login_cancel_frm')
        && View::chkFormCert($cert, 'login_ga_frm') && !View::chkFormCert($cert, 'login_ga_frm'), "Code certificate $lang");
    View::setError('GA_wrong', 'login_ga_frm', false);
    $retry = $twig->render('account/login/index.twig', ['login_ga_retry'=>true] + $second);
    checkForm(str_contains($retry, $text['auth.error.ga_wrong']) && str_contains($retry, 'name="__Capt"')
        && !str_contains($retry, $text['captcha.wrong']) && !str_contains($retry, $text['captcha.turnstile_wrong']), "Retry $lang");
    foreach ([1, 2] as $mode) {
        $retryContext = ['login_ga_retry'=>true] + $second;
        $retryContext['_cfg']['Account_LoginCaptcha'] = $mode;
        $_SESSION['_captTS']['login_ga_frm'] = time();
        $retryHtml = $twig->render('account/login/index.twig', $retryContext);
        checkForm(str_contains($retryHtml, 'name="__Capt"'), "Second factor CAPTCHA $mode $lang");
        $doc->loadHTML('<?xml encoding="UTF-8">' . $retryHtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $cert = $xpath->evaluate('string(//form[@name="login_ga_frm"]//input[@name="__Cert"]/@value)');
        $_SESSION['_capt']['login_ga_frm'] = 'ABC123';
        $_IN = $_POST = ['__Cert'=>$cert, '__Capt'=>'WRONG'];
        try {
            View::checkFormSecurity('login_ga_frm');
            throw new RuntimeException("Missing CAPTCHA rejection $mode $lang");
        } catch (FormAbortException $failure) {
            checkForm($failure->getMessage() === 'captcha_wrong', "CAPTCHA error $mode $lang");
        }
        checkForm(!View::chkFormCert($cert, 'login_ga_frm') && !isset($_SESSION['_capt']['login_ga_frm']),
            "Rejected CAPTCHA consumed both controls $mode $lang");
        $retryHtml = $twig->render('account/login/index.twig', $retryContext);
        checkForm(str_contains($retryHtml, 'name="__Capt"') && str_contains($retryHtml, $text['captcha.wrong']),
            "CAPTCHA feedback $mode $lang");
        $doc->loadHTML('<?xml encoding="UTF-8">' . $retryHtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $cert = $xpath->evaluate('string(//form[@name="login_ga_frm"]//input[@name="__Cert"]/@value)');
        $_SESSION['_capt']['login_ga_frm'] = 'ABC123';
        $_IN = $_POST = ['__Cert'=>$cert, '__Capt'=>'ABC123'];
        View::checkFormSecurity('login_ga_frm');
        checkForm(!View::chkFormCert($cert, 'login_ga_frm') && !isset($_SESSION['_capt']['login_ga_frm']),
            "One-time retry controls $mode $lang");
        $cancelCert = $xpath->evaluate('string(//form[@name="login_cancel_frm"]//input[@name="__Cert"]/@value)');
        $_IN = $_POST = ['__Cert'=>$cancelCert];
        View::checkFormSecurity('login_cancel_frm');
        checkForm(!View::chkFormCert($cancelCert, 'login_cancel_frm'), "Cancel certificate $mode $lang");
    }
    $_IN = $_POST = [];
    $confirm = ['tpl_module'=>'confirm'] + $context;
    $confirm['_cfg']['Confirm_Captcha'] = 0;
    foreach (['login'=>'login', 'register'=>'register', 'recovery'=>'reset_pass', 'change_mail'=>'change_mail'] as $hint => $routeName) {
        $model = ['_SESSION'=>['_confirm_code_mode'=>'long', '_confirm_back'=>$hint]] + $confirm;
        $guest = $twig->render('confirm/index.twig', $model);
        checkForm(!str_contains($guest, 'name="resend_btnresend"') && str_contains($guest, 'name="Code"')
            && str_contains($guest, 'href="account/' . $routeName . '"') && str_contains($guest, $text['confirm.back_' . $hint]),
            "Guest email confirmation $lang $hint");
    }
    foreach (['register','recovery','change_mail','BFLOGIN','SECLOGIN',''] as $reason) {
        $page = $twig->render('confirm/index.twig', ['confirm_context'=>$reason, '_SESSION'=>[]] + $confirm);
        checkForm(str_contains($page, $text['confirm.hint_' . strtolower($reason ?: 'generic')])
            && !str_contains($page, 'name="resend_btnresend"')
            && substr_count($page, 'name="url" value="confirm"') === 3, "Confirmation hint and controls $reason $lang");
    }
    $sms = $twig->render('confirm/index.twig', ['_SESSION'=>['_confirm_sms'=>['id'=>1], '_confirm_code_mode'=>'short']] + $confirm);
    checkForm(str_contains($sms, $text['confirm.hint_sms']) && !str_contains($sms, $text['confirm.hint_email']), "SMS hint $lang");
    foreach (['short','long'] as $mode) {
        $model = ['confirm_can_resend'=>true, '_SESSION'=>['_confirm_code_mode'=>$mode]] + $confirm;
        checkForm(str_contains($twig->render('confirm/index.twig', $model), 'name="resend_btnresend"'), "Bound resend $lang $mode");
    }
    $context['tpl_module'] = 'account/register';
    foreach (['account/register/index.twig', 'account/register/form.twig'] as $template) {
        $closed = $twig->render($template, $context);
        checkForm(str_contains($closed, $text['auth.register.closed.text']) && !str_contains($closed, 'name="register_frm"')
            && !str_contains($closed, 'name="Invite"'), "Closed registration $lang $template");
        $open = $context;
        $open['_cfg']['Account_RegMode'] = '1';
        checkForm(str_contains($twig->render($template, $open), 'name="register_frm"'), "Open registration $lang $template");
    }
}

// Exercise the presentation layer with the local image fixture as inert challenge HTML.
foreach (View::translationLanguages() as $lang) {
    $_GS['lang'] = $lang;
    $text = View::translationReadBundledFile($lang);
    foreach (['captcha.wrong', 'captcha.turnstile_wrong', 'auth.error.ga_wrong', 'account.error.ga_wrong'] as $key) {
        checkForm(!empty($text[$key]), "Missing $lang $key");
    }
    $context = ['_cfg'=>$_cfg, 'tpl_module'=>'account/login', 'current_lang'=>$lang, '_GET'=>[]];
    foreach (['default'=>'captcha.wrong', 'turnstile'=>'captcha.turnstile_wrong',
        ''=>'captcha.wrong', 'unknown'=>'captcha.wrong'] as $service => $key) {
        $context['_cfg']['Captcha_Service'] = $service;
        $other = $service === 'turnstile' ? 'captcha.wrong' : 'captcha.turnstile_wrong';
        foreach ([
            ['account/login/index.twig', 'login_frm', []],
            ['account/login/box.twig', 'login_frm', []],
            ['account/login/index.twig', 'login_ga_frm', ['login_ga'=>true, 'login_ga_retry'=>true]],
            ['captcha.twig', 'edit_frm', ['form'=>'edit_frm', '__Capt'=>'fixture']],
        ] as [$template, $form, $extra]) {
            View::setError('captcha_wrong', $form, false);
            $html = $twig->render($template, $extra + $context);
            checkForm(substr_count($html, $text[$key]) === 1 && !str_contains($html, $text[$other])
                && !str_contains($html, $text['auth.error.ga_wrong']), "CAPTCHA feedback $lang $service $form $template");
        }
    }
    $context['_cfg']['Captcha_Service'] = 'turnstile';
    $_cfg['Translations_' . $lang] = json_encode(['captcha.turnstile_wrong'=>'Check <fixture>', 'captcha.wrong'=>'Old text']);
    View::translationClearCache();
    View::setError('captcha_wrong', 'login_frm', false);
    $html = $twig->render('account/login/index.twig', $context);
    checkForm(str_contains($html, 'Check &lt;fixture&gt;') && !str_contains($html, 'Old text'), "CAPTCHA override $lang");
    unset($_cfg['Translations_' . $lang]);
    View::translationClearCache();
}
echo "Account form checks passed.\n";
