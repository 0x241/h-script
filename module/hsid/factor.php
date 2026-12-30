<?php
declare(strict_types=1);
use HScript\Database\Connection;
use HScript\Security\LoginTotp;

function hsIdFactor(Connection $db, int $uid, string $secret, mixed $code, string $ip, int $now): bool {
    if ($secret === '' || $uid < 1) return false;
    return LoginTotp::allowAttempt($db, $uid, $ip, $now)
        && LoginTotp::verifyOnce($db, $uid, $secret, $code, $now);
}
