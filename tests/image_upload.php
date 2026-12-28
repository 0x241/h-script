<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/module/files/lib.php';

function imageCheck(bool $condition, string $message): void
{
	if (!$condition)
		throw new RuntimeException($message);
}

function imageReject(callable $read, string $reason = 'invalid'): void
{
	try {
		$read();
	} catch (InvalidArgumentException $e) {
		imageCheck($e->getMessage() === $reason, 'Unexpected rejection reason');
		return;
	}
	throw new RuntimeException('Invalid image accepted');
}

$root = sys_get_temp_dir() . '/images-' . bin2hex(random_bytes(12));
imageCheck(mkdir($root, 0700), 'Fixture directory');
$file = $root . '/source';
$source = imagecreatetruecolor(24, 16);
imagefill($source, 0, 0, imagecolorallocate($source, 32, 128, 192));
$marker = 'Synthetic image note';
try {
	foreach (['gif' => 'imagegif', 'jpeg' => 'imagejpeg', 'webp' => 'imagewebp', 'png' => 'imagepng'] as $ext => $encode)
	{
		imageCheck($encode($source, $file), 'Fixture encoder ' . $ext);
		if ($ext === 'jpeg')
		{
			$jpeg = file_get_contents($file);
			$comment = "\xff\xfe" . pack('n', strlen($marker) + 2) . $marker;
			file_put_contents($file, substr_replace($jpeg, $comment, 2, 0));
		}
		clearstatcache(true, $file);
		$upload = ['name' => 'Фото (1).' . strtoupper($ext), 'type' => 'image/' . $ext,
			'size' => filesize($file), 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK];
		imageReject(fn() => imageReadUpload($upload, false)); // Local files are not HTTP uploads.
		[$image, $type] = imageDecodeFile($file, $upload, false);
		$name = imageStore($image, $type, $root);
		$output = $root . '/' . $name;
		$suffix = $ext === 'jpeg' ? 'jpg' : $ext;
		imageCheck((bool)preg_match('/^[0-9a-f]{32}\.' . $suffix . '$/D', $name), 'Public name');
		imageCheck($name !== imageStore($image, $type, $root), 'Random filename reused');
		imageCheck((fileperms($output) & 0777) === 0644, 'Image permissions');
		imageCheck(!str_contains(file_get_contents($output), $marker), 'JPEG comment retained');
		[$copy, $format] = imageDecodeFile($output, ['name' => $name, 'size' => filesize($output)] + $upload, false);
		imageCheck($format === $type && imagesx($copy) === 24 && imagesy($copy) === 16, 'Editor roundtrip');
		$pixel = imagecolorsforindex($copy, imagecolorat($copy, 12, 8));
		imageCheck(abs($pixel['blue'] - 192) < 12 && abs($pixel['red'] - 32) < 12, 'Pixel color changed');
		if ($ext === 'webp')
		{
			imageReject(fn() => imageDecodeFile($file, $upload, true));
			continue;
		}
		[$avatar, $type] = imageDecodeFile($file, $upload, true);
		imageCheck(imageStore($avatar, $type, $root, 42) === '42.jpg', 'Avatar URL changed');
		$copy = imagecreatefromjpeg($root . '/42.jpg');
		imageCheck(imagesx($copy) === 256 && imagesy($copy) === 256, 'Avatar roundtrip');
	}
	foreach (['Screenshot 2026-12-28 at 10.15.30.png', "O'Brien, [2]+photo.png",
		"Screenshot 2026-12-28 at 10.15.30\u{202F}AM.png", 'фото — копия.png', 'icon@2x.png',
		'John’s photo.png', 'Скан №1.png', 'my.photo.png', 'Screenshot_com.android.chrome.png'] as $name)
		imageDecodeFile($file, ['name' => $name] + $upload, false);
	foreach (['', '.png', 'image', 'photo.txt', 'photo.png.txt', 'photo .png',
		'photo..png', ' photo.png', 'C:photo.png', "photo\u{202F}.png", "photo\u{202E}.png", '../photo.png', 'folder\photo.png',
		"photo\0.png", "photo.png\n", 'photo.png ', str_repeat('a', 252) . '.png', []] as $name)
		imageReject(fn() => imageDecodeFile($file, ['name' => $name] + $upload, false));
	foreach ([['full_path' => 'folder/photo.png'], ['type' => 'image/jpeg'], ['size' => 0], ['size' => $upload['size'] + 1],
		['name' => 'photo.jpg', 'type' => 'image/jpeg']] as $change)
		imageReject(fn() => imageDecodeFile($file, $change + $upload, false));
	imageReject(fn() => imageReadUpload(['error' => UPLOAD_ERR_PARTIAL] + $upload, false), 'empty');
	imageReject(fn() => imageReadUpload(['error' => UPLOAD_ERR_INI_SIZE] + $upload, true), 'large');
	imageReject(fn() => imageReadUpload(['tmp_name' => []] + $upload, false));

	// A header alone is insufficient, even if both MIME and dimensions are recognized.
	$header = substr(file_get_contents($file), 0, 33);
	foreach (['', 'Plain fixture text', $header] as $bytes)
	{
		file_put_contents($file, $bytes);
		clearstatcache(true, $file);
		imageReject(fn() => imageDecodeFile($file, ['name' => 'photo.txt.png', 'size' => strlen($bytes)] + $upload, false));
	}
	foreach ([true, false] as $avatar)
	{
		$bytes = ($avatar ? 5 : 10) * 1024 * 1024 + 1;
		$stream = fopen($file, 'wb');
		ftruncate($stream, $bytes);
		fclose($stream);
		clearstatcache(true, $file);
		imageReject(fn() => imageDecodeFile($file, ['size' => $bytes] + $upload, $avatar), 'large');
	}
	$bytes = file_put_contents($file, 'GIF89a' . pack('vv', 6001, 1) . str_repeat("\0", 8));
	clearstatcache(true, $file);
	imageReject(fn() => imageDecodeFile($file, ['name' => 'wide.gif', 'type' => 'image/gif', 'size' => $bytes], false), 'resolution');
	// A small asymmetric image with a synthetic IFD0 orientation tag.
	imagefilledrectangle($source, 0, 0, 11, 7, imagecolorallocate($source, 240, 20, 20));
	imagejpeg($source, $file, 100);
	$jpeg = file_get_contents($file);
	$corners = [1 => [3, 3], [20, 3], [20, 12], [3, 12], [3, 3], [12, 3], [12, 20], [3, 20]];
	foreach ($corners as $orientation => [$x, $y])
	{
		$exif = "Exif\0\0II" . pack('vVvvvVvvV', 42, 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
		$segment = "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif;
		$bytes = file_put_contents($file, substr_replace($jpeg, $segment, 2, 0));
		clearstatcache(true, $file);
		[$oriented, $type] = imageDecodeFile($file,
			['name' => 'camera.jpg', 'type' => 'image/jpeg', 'size' => $bytes], false);
		$saved = $root . '/' . imageStore($oriented, $type, $root);
		$copy = imagecreatefromjpeg($saved);
		$rgb = imagecolorsforindex($copy, imagecolorat($copy, $x, $y));
		imageCheck([imagesx($copy), imagesy($copy)] === ($orientation >= 5 ? [16, 24] : [24, 16])
			&& $rgb['red'] > 180 && $rgb['blue'] < 90, 'Orientation ' . $orientation);
		imageCheck(!str_contains(file_get_contents($saved), "Exif\0\0"), 'EXIF retained');
	}
	// A directory at the target path forces a rename failure even as root.
	mkdir($root . '/43.jpg', 0700);
	try {
		imageStore($source, IMAGETYPE_PNG, $root, 43);
		throw new LogicException('Write failure was not reported');
	} catch (RuntimeException $e) {
		imageCheck($e->getMessage() === 'write', 'Unexpected write error');
	} finally {
		rmdir($root . '/43.jpg');
	}
	imageCheck(glob($root . '/.*.tmp') === [], 'Temporary output left behind');
} finally {
	foreach (new FilesystemIterator($root) as $entry)
		unlink($entry->getPathname());
	rmdir($root);
}
echo "Image upload policies and roundtrips passed.\n";
