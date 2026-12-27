<?php

function getUploadedFileName($f)
{
	$fn = $_FILES[$f]['tmp_name'];
	if (!$_FILES[$f]['error'] and is_uploaded_file($fn))
		return $fn;
	return false;
}

// Keep a hard pixel cap even when PHP has no memory limit. GD and its
// decoders may allocate outside the PHP heap. Reserve space for resizing.
function imageFitsBudget(int $width, int $height, int $available): bool
{
	if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000)
		return false;
	$budget = min(12500000, intdiv(max(0, $available - 8 * 1024 * 1024), 12));
	return $width <= intdiv($budget, $height);
}

function imageLoadAny($fn, &$tooLarge = false)
{
	$tooLarge = false;
	if (!is_readable($fn))
		return false;
	$size = @getimagesize($fn);
	$loaders = [IMAGETYPE_GIF => 'imagecreatefromgif', IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng'];
	if (!$size || !isset($loaders[$size[2]]))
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

function imageResize($im0, $w2, $h2)
{
	$im2 = imagecreatetruecolor($w2, $h2);
	imagefilledrectangle($im2, 0, 0, $w2, $h2, imagecolorallocate($im2, 255, 255, 255));
	$w0 = imagesx($im0);
	$h0 = imagesy($im0);
	if (($w0 < 10) or ($h0 < 10))
		return $im2;
	$coef = min($w0 / $w2, $h0 / $h2);
	$w1 = round($w2 * $coef);
	$h1 = round($h2 * $coef);
	imagecopyresampled(
		$im2,
		$im0,
		0, 0,
		(int)round(max(0, ($w0 - $w1) / 2)), (int)round(max(0, ($h0 - $h1) / 2)),
		$w2, $h2,
		(int)$w1, (int)$h1
	);
	return $im2;
}

function imageLoad($f, &$tooLarge = false)
{
	if ($fn = getUploadedFileName($f))
		if ($im = imageLoadAny($fn, $tooLarge))
			return $im;
	return false;
}

?>
