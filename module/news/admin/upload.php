<?php

use HScript\Template\View;

$_auth = 90;
$_smode = 1;
require_once('module/auth.php');
require_once('module/files/lib.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function newsUploadError(string $reason, int $status): never
{
	http_response_code($status);
	echo json_encode(['error' => ['message' => View::_t('news.upload.' . $reason)]], JSON_UNESCAPED_UNICODE);
	exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
{
	header('Allow: POST');
	newsUploadError('method', 405);
}

// One editor form may upload multiple images before its single-use save.
$cert = $_SERVER['HTTP_X_HS_FORM_CERT'] ?? '';
$certValid = false;
foreach (['news/admin/news_frm', 'faq/admin/faq_frm'] as $form)
	foreach ((array)($_SESSION['_cert'][$form] ?? []) as $sessionCert)
		if (is_string($cert) && $cert !== '' && hash_equals((string)$sessionCert, $cert))
		{
			$certValid = true;
			break 2;
		}
if (!$certValid || !\HScript\Security\BrowserMutation::valid('__Cert'))
	newsUploadError('session', 403);

$directory = 'upload/news';
try {
	[$image, $type] = imageReadUpload($_FILES['upload'] ?? null, false);
	$fileName = imageStore($image, $type, $directory);
} catch (InvalidArgumentException $e) {
	newsUploadError($e->getMessage(), 400);
} catch (Throwable) {
	newsUploadError('write', 500);
}

$rootPath = parse_url((string)$_GS['root_url'], PHP_URL_PATH);
$uploadUrl = rtrim('/' . ltrim((string)$rootPath, '/'), '/') . '/' . $directory . '/' . $fileName;
echo json_encode(['url' => $uploadUrl], JSON_UNESCAPED_SLASHES);
