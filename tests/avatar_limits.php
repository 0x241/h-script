<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/module/files/lib.php';
if (!imageFitsBudget(4000, 3000, 256 * 1024 * 1024)
	|| !imageFitsBudget(4032, 3024, 256 * 1024 * 1024)
	|| imageFitsBudget(4032, 3024, 128 * 1024 * 1024)
	|| !imageFitsBudget(5000, 2500, PHP_INT_MAX)
	|| imageFitsBudget(5000, 2501, PHP_INT_MAX)
	|| imageFitsBudget(6000, 6000, PHP_INT_MAX)
	|| imageFitsBudget(6001, 20, PHP_INT_MAX)
	|| imageFitsBudget(2000, 2000, 16 * 1024 * 1024)
	|| imageFitsBudget(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX)
	|| imageFitsBudget(0, 1, PHP_INT_MAX))
	throw new RuntimeException('Avatar dimension or memory policy failed');
$file = tempnam(sys_get_temp_dir(), 'avatar-');
try {
	file_put_contents($file, 'invalid');
	if (imageLoadAny($file, $large) !== false || $large)
		throw new RuntimeException('Malformed image');
	$source = imagecreatetruecolor(20, 12);
	foreach (['imagegif', 'imagejpeg', 'imagepng'] as $encode) {
		if (!$encode($source, $file)) throw new RuntimeException('Cannot write fixture');
		$image = imageLoadAny($file, $large);
		if (!$image || $large || imagesx($image) !== 20 || imagesy($image) !== 12)
			throw new RuntimeException('Supported format rejected');
	}
	// Decode must not run when the inspected dimensions exceed the budget.
	file_put_contents($file, 'GIF89a' . pack('vv', 6001, 1) . str_repeat("\0", 8));
	if (imageLoadAny($file, $large) !== false || !$large)
		throw new RuntimeException('Expected rejection during metadata check');
} finally {
	unlink($file);
}
echo "Avatar limits passed.\n";
