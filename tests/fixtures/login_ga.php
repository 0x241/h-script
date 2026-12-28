<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__, 2) . '/module/account/ga/class.GoogleAuthenticator.php';

function loginFixtureWrongCode(GoogleAuthenticator $ga, string $secret): string
{
	// Exclude all accepted codes, including the next window if the clock rolls over.
	$step = intdiv(time(), 30);
	$codes = [];
	for ($i = -1; $i <= 2; ++$i)
		$codes[] = $ga->getCode($secret, $step + $i);
	$wrong = array_diff(['000000', '111111', '222222', '333333', '444444'], $codes);
	return reset($wrong);
}
