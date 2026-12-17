<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Db;

/**
 * Narrows database column values (PDO returns strings, ints or null depending on the
 * driver) to the scalar the adapter expects, without silently casting anything else.
 */
final class Row
{
    public static function int(mixed $value, int $default = 0): int
    {
        return match (true) {
            \is_int($value) => $value,
            \is_string($value) && preg_match('/^-?\d{1,18}$/D', $value) === 1 => (int) $value,
            default => $default,
        };
    }

    public static function str(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_int($value) || \is_float($value) => (string) $value,
            default => '',
        };
    }
}
