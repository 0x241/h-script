<?php

declare(strict_types=1);

namespace HScript\Account;

use DateTimeImmutable;
use DateTimeZone;

final class AdminUserStatus
{
    public static function accepts(mixed $state, int $current): bool
    {
        // Only canonical POST strings. The reserved value means "keep", never "assign".
        return in_array($state, ['0', '1', '2', '3'], true) || ($state === '4' && $current === 4);
    }

    private static function format(string $lang): string
    {
        return $lang === 'ru' ? 'd.m.Y H:i' : 'm/d/Y H:i';
    }

    public static function parseDeadline(mixed $input, string $lang, int $now): ?string
    {
        if (!is_string($input) || strlen($input) !== 16 || str_contains($input, "\0")) return null;
        $format = self::format($lang);
        $date = DateTimeImmutable::createFromFormat('!' . $format, $input, new DateTimeZone('UTC'));
        // PHP normalizes overflowing dates and accepts variable widths. Require an exact round trip.
        if (!$date || $date->format($format) !== $input || $date->getTimestamp() <= $now) return null;
        return $date->format('YmdHis');
    }

    public static function displayDeadline(string $stamp, string $lang): string
    {
        if ($stamp === '' || $stamp === '0') return '';
        $date = DateTimeImmutable::createFromFormat('!YmdHis', $stamp, new DateTimeZone('UTC'));
        if (!$date || $date->format('YmdHis') !== $stamp) return $stamp;
        return $date->format(self::format($lang));
    }
}
