<?php

// Keep a hard pixel cap even when PHP has no memory limit. GD and its
// decoders may allocate outside the PHP heap. Reserve space for resizing.
function imageFitsBudget(int $width, int $height, int $available): bool
{
	if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000)
		return false;
	$budget = min(12500000, intdiv(max(0, $available - 8 * 1024 * 1024), 12));
	return $width <= intdiv($budget, $height);
}

function imageLoadAny($fn, &$tooLarge = false, ?int $expected = null)
{
	$tooLarge = false;
	if (!is_readable($fn))
		return false;
	$size = @getimagesize($fn);
	$loaders = [IMAGETYPE_GIF => 'imagecreatefromgif', IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng'];
	if ($expected === IMAGETYPE_WEBP)
		$loaders[IMAGETYPE_WEBP] = 'imagecreatefromwebp';
	if (!$size || !isset($loaders[$size[2]]) || ($expected !== null && $expected !== $size[2]))
		return false;
	$limit = ini_parse_quantity(ini_get('memory_limit'));
	$available = $limit < 0 ? PHP_INT_MAX : max(0, $limit - memory_get_usage(true));
	if (!imageFitsBudget($size[0], $size[1], $available))
	{
		$tooLarge = true;
		return false;
	}
	$loader = $loaders[$size[2]];
	if (!function_exists($loader))
		return false;
	try {
		$image = @$loader($fn);
	} catch (Throwable) {
		return false;
	}
	return $image && imagesx($image) === $size[0] && imagesy($image) === $size[1] ? $image : false;
}

function imageReadUpload(mixed $upload, bool $avatar): array
{
	if (is_array($upload) && in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true))
		throw new InvalidArgumentException('large');
	if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK)
		throw new InvalidArgumentException('empty');
	$file = $upload['tmp_name'] ?? null;
	if (!is_string($file) || str_contains($file, "\0") || !is_uploaded_file($file))
		throw new InvalidArgumentException('invalid');

	return imageDecodeFile($file, $upload, $avatar);
}

// Only call with a server-owned path. Client names never enter a filesystem path.
function imageDecodeFile(string $file, array $upload, bool $avatar): array
{
	$bytes = @filesize($file);
	if (!$bytes || $bytes !== ($upload['size'] ?? null))
		throw new InvalidArgumentException('invalid');
	if ($bytes > ($avatar ? 5 : 10) * 1024 * 1024)
		throw new InvalidArgumentException('large');

	$name = $upload['name'] ?? null;
	// Only the final extension describes the format. The display name is never
	// reused for storage, so dots, punctuation and localised dates are fine.
	if (!is_string($name) || strlen($name) > 255 || (array_key_exists('full_path', $upload) && $upload['full_path'] !== $name)
		|| preg_match('~[/\\\\:\p{C}]~u', $name) !== 0
		|| !preg_match('/\A[^.\p{Z}].*?(?<![.\p{Z}])\.(jpe?g|png|gif|webp)\z/iu', $name, $match))
		throw new InvalidArgumentException('invalid');
	$type = match (strtolower($match[1])) {
		'jpg', 'jpeg' => IMAGETYPE_JPEG,
		'png' => IMAGETYPE_PNG,
		'gif' => IMAGETYPE_GIF,
		'webp' => IMAGETYPE_WEBP,
	};
	$mime = image_type_to_mime_type($type);
	if (($avatar && $type === IMAGETYPE_WEBP) || ($upload['type'] ?? null) !== $mime
		|| !class_exists(finfo::class) || @(new finfo(FILEINFO_MIME_TYPE))->file($file) !== $mime)
		throw new InvalidArgumentException('invalid');

	$image = imageLoadAny($file, $tooLarge, $type);
	if (!$image)
		throw new InvalidArgumentException($tooLarge ? 'resolution' : 'invalid');
	if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data'))
	{
		// Preserve the camera's display orientation before dropping its tags.
		$metadata = @exif_read_data($file, 'IFD0', true, false);
		$orientation = (int)($metadata['IFD0']['Orientation'] ?? 1);
		if (in_array($orientation, [2, 4, 5, 7], true)
			&& !imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL))
			throw new RuntimeException('orientation');
		$degrees = match ($orientation) {
			3 => 180,
			5, 8 => 90,
			6, 7 => -90,
			default => 0,
		};
		if ($degrees && !($image = imagerotate($image, $degrees, 0)))
			throw new RuntimeException('orientation');
	}
	return [$image, $type];
}

function imageResize($im0, $w2, $h2)
{
	$im2 = imagecreatetruecolor($w2, $h2);
	imagefilledrectangle($im2, 0, 0, $w2, $h2, imagecolorallocate($im2, 255, 255, 255));
	$w0 = imagesx($im0);
	$h0 = imagesy($im0);
	$coef = min($w0 / $w2, $h0 / $h2);
	$w1 = round($w2 * $coef);
	$h1 = round($h2 * $coef);
	if (!imagecopyresampled(
		$im2,
		$im0,
		0, 0,
		(int)round(max(0, ($w0 - $w1) / 2)), (int)round(max(0, ($h0 - $h1) / 2)),
		$w2, $h2,
		(int)$w1, (int)$h1
	))
		throw new RuntimeException('resize');
	return $im2;
}

// Publish only freshly encoded pixels. Keep the avatar URL stable on replacement.
function imageStore(GdImage $image, int $type, string $directory, ?int $avatarId = null): string
{
	$directory = rtrim($directory, '/');
	if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)))
		throw new RuntimeException('directory');
	if ($avatarId !== null)
	{
		$image = imageResize($image, 256, 256);
		$type = IMAGETYPE_JPEG;
	}
	$extension = match ($type) {
		IMAGETYPE_JPEG => 'jpg',
		IMAGETYPE_PNG => 'png',
		IMAGETYPE_GIF => 'gif',
		IMAGETYPE_WEBP => 'webp',
	};
	$name = ($avatarId ?? bin2hex(random_bytes(16))) . '.' . $extension;
	$temp = $directory . '/.' . bin2hex(random_bytes(16)) . '.tmp';
	$stream = @fopen($temp, 'xb');
	if (!$stream)
		throw new RuntimeException('create');
	try {
		if (!imageresolution($image, 96, 96) || !imagesavealpha($image, true))
			throw new RuntimeException('encode');
		$ok = match ($type) {
			IMAGETYPE_JPEG => @imagejpeg($image, $stream, 90),
			IMAGETYPE_PNG => @imagepng($image, $stream),
			IMAGETYPE_GIF => @imagegif($image, $stream),
			IMAGETYPE_WEBP => @imagewebp($image, $stream, 90),
		};
		if (!$ok || (is_resource($stream) && (!fflush($stream) || !fclose($stream))))
			throw new RuntimeException('encode');
		// GD can report success even when the encoder produced no output.
		$size = @getimagesize($temp);
		if (!$size || $size[2] !== $type || $size[0] !== imagesx($image) || $size[1] !== imagesy($image)
			|| !@chmod($temp, 0644) || !@rename($temp, $directory . '/' . $name))
			throw new RuntimeException('write');
		return $name;
	} finally {
		if (is_resource($stream))
			fclose($stream);
		if (is_file($temp))
			@unlink($temp);
	}
}
