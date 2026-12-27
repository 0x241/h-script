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
        View::setError('GA_wrong', 'login_frm', false);
        $html = $twig->render($template, $context);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $form = $xpath->query('//form[@name="login_frm" and @method="post"]')->item(0);
        checkForm($form !== null, "Missing form $template");
        $field = static fn($name) => $xpath->query(".//input[@name='$name']", $form)->item(0);
        $ga = $field('GA');
        checkForm($ga && !$ga->hasAttribute('required') && $ga->getAttribute('autocomplete') === 'one-time-code'
            && $ga->getAttribute('type') === 'text' && $ga->getAttribute('value') === '', "Optional code $template");
        checkForm($field('Pass')->getAttribute('type') === 'password' && $field('Pass')->getAttribute('value') === ''
            && $field('URL')->getAttribute('value') === $route && $field('Remember') !== null, "Login controls $template");
        checkForm(str_contains($form->textContent, $text['auth.field.ga_code'])
            && str_contains($form->textContent, $text['auth.error.ga_wrong']), "Code label and error $lang $template");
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
    $_IN = $_POST = [];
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
echo "Account form checks passed.\n";
