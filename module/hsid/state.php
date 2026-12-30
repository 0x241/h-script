<?php
declare(strict_types=1);

function hsIdConsumeState(mixed $state, int $uid): ?array
{
    $tx = $_SESSION['hsid_tx'] ?? null;
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !$tx || $tx['uid'] !== $uid || time() >= $tx['expires']
        || !is_string($state) || !hash_equals($tx['state'], $state)) return null;
    unset($_SESSION['hsid_tx']);
    return $tx;
}
