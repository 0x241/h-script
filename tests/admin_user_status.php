<?php

declare(strict_types=1);

use HScript\Account\AdminUserStatus;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/Account/AdminUserStatus.php';

date_default_timezone_set('Asia/Tokyo');
$now = gmmktime(23, 58, 0, 2, 28, 2032);
foreach (['ru' => 'd.m.Y H:i', 'en' => 'm/d/Y H:i'] as $lang => $format) {
    foreach ([60, 120, 86400, 172800] as $offset) {
        $input = gmdate($format, $now + $offset);
        $stamp = gmdate('YmdHis', $now + $offset);
        if (AdminUserStatus::parseDeadline($input, $lang, $now + 59) !== $stamp
            || AdminUserStatus::displayDeadline($stamp, $lang) !== $input) {
            throw new RuntimeException("UTC round trip failed for $lang $input");
        }
    }
    $future = gmdate($format, $now + 120);
    $invalid = $lang === 'ru'
        ? ['29.02.2033 18:10', '31.04.2032 12:00', '01.13.2032 11:10', '02/29/2032 00:00', '1.03.2032 09:00']
        : ['02/29/2033 18:10', '04/31/2032 12:00', '13/01/2032 11:10', '29.02.2032 00:00', '3/01/2032 09:00'];
    foreach ([...$invalid, null, [], '', ' ', 'tomorrow', gmdate($format, $now - 60), gmdate($format, $now),
        $future . ' ', " $future", $future . "\n", $future . ':00', $future . 'Z', substr($future, 0, -1) . "\0",
        substr($future, 0, 11) . '24:00', substr($future, 0, 11) . '23:60', substr($future, 0, 11) . '1:00'] as $bad) {
        if (AdminUserStatus::parseDeadline($bad, $lang, $now) !== null)
            throw new RuntimeException("Accepted invalid $lang deadline " . json_encode($bad));
    }
}

foreach ([0, 1, 2, 3, 4] as $current) {
    foreach (['0', '1', '2', '3', '4', '04', '4 ', ' 1', '1.0', '1e0', '+1', '-0', '00', '5', '9', '', ['1'], 1, null] as $state) {
        $allowed = in_array($state, ['0', '1', '2', '3'], true) || ($state === '4' && $current === 4);
        if (AdminUserStatus::accepts($state, $current) !== $allowed)
            throw new RuntimeException("Unexpected transition from $current to " . json_encode($state));
    }
}
echo "Admin user status and UTC deadline tests passed.\n";
