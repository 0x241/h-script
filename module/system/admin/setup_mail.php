<?php

use HScript\Http\ContentSecurityPolicy;
use HScript\Mail\EmailTemplate;
use HScript\Template\View;

$module = 'Mail';
$setup_preserve_empty = array('Password');
require_once('module/admin/setup.php');

$mail_path = $_rwlinks['system/admin/setup_mail'][0];
$preview_link = '/' . $_GS['root_dir'] . $mail_path;
// The router can also dispatch an ID and suffix to this module.
$canonical_route = ($_GS['locale_route']['path'] ?? null) === $mail_path;
if (_GET('preview'))
{
	$lang = _GET('lang');
	$preview_lang = View::getLang(is_string($lang) ? $lang : '');
	$content = View::emailContent('AskConfirmSECLOGIN', array(
		'name' => $preview_lang === 'ru' ? 'Иван' : 'Alex',
		'login' => 'demo-user',
		'code' => '0f59118c2b06d9852dfa04bd7a0a84ae',
		'url' => fullURL(moduleToLink('confirm')),
	), $preview_lang);
	$frameable = $canonical_route && ($_GET['preview'] ?? null) === '1'
		&& in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true);
	$html = EmailTemplate::render(
		$content['subject'] ?? 'H-Script',
		$content['message'] ?? 'Email translation is not configured.',
		(string)($_cfg['Sys_SiteName'] ?? 'H-Script'),
		(string)($_GS['root_url'] ?? ''),
		$frameable ? ContentSecurityPolicy::nonce() : null
	);
	header('Content-Type: text/html; charset=utf-8');
	if ($frameable)
		ContentSecurityPolicy::apply('mail-preview', $_cfg);
	echo $html;
	exit;
}

if ($canonical_route)
	ContentSecurityPolicy::apply('mail-settings', $_cfg, ContentSecurityPolicy::mailPreviewFrameSource(
		$preview_link, (string)($_SERVER['HTTP_HOST'] ?? ''), $_GS['https']
	));
View::setPage('email_preview_url', $preview_link . '?preview=1', 0);
View::setPage('email_preview_langs', View::translationLanguages(), 0);
View::setPage('mail_translations_url', fullURL(moduleToLink('translations/admin')) . '?prefix=mail.', 0);

View::showPage();

?>
