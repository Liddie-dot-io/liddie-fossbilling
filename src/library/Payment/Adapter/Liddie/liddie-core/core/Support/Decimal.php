<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support;

/**
 * Exact comparison of non-negative decimal amounts held as strings. Money is never
 * compared as floats: a JSON number is first turned into the shortest decimal that
 * round-trips to the same double, then compared digit by digit.
 */
final class Decimal
{
    private const PLAIN = '/^\d{1,30}(\.\d{1,30})?$/D';

    public static function isPlainDecimal(string $value): bool
    {
        return preg_match(self::PLAIN, $value) === 1;
    }

    /** "0012.500" -> "12.5", "0.0" -> "0". */
    public static function normalize(string $value): string
    {
        if (!self::isPlainDecimal($value)) {
            throw new \InvalidArgumentException('Not a plain non-negative decimal');
        }
        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $integer = ltrim($integer, '0');
        $fraction = rtrim($fraction, '0');

        return ($integer === '' ? '0' : $integer) . ($fraction === '' ? '' : '.' . $fraction);
    }

    /** -1, 0 or 1. */
    public static function compare(string $a, string $b): int
    {
        [$ai, $af] = array_pad(explode('.', self::normalize($a), 2), 2, '');
        [$bi, $bf] = array_pad(explode('.', self::normalize($b), 2), 2, '');
        if (\strlen($ai) !== \strlen($bi)) {
            return \strlen($ai) <=> \strlen($bi);
        }
        $width = max(\strlen($af), \strlen($bf));

        return strcmp($ai . str_pad($af, $width, '0'), $bi . str_pad($bf, $width, '0')) <=> 0;
    }

    /**
     * Exact product of a non-negative decimal and a small non-negative integer, as a
     * normalized plain decimal ("12.5" x 16 = "200").
     */
    public static function multiplyBy(string $value, int $factor): string
    {
        if ($factor < 0 || $factor > 1_000_000) {
            throw new \InvalidArgumentException('The factor must be an integer from 0 to 1000000');
        }
        [$integer, $fraction] = array_pad(explode('.', self::normalize($value), 2), 2, '');
        $digits = $integer . $fraction;
        $result = '';
        $carry = 0;
        for ($i = \strlen($digits) - 1; $i >= 0; $i--) {
            $product = ((int) $digits[$i]) * $factor + $carry;
            $result = (string) ($product % 10) . $result;
            $carry = intdiv($product, 10);
        }
        if ($carry > 0) {
            $result = (string) $carry . $result;
        }
        $scale = \strlen($fraction);
        if ($scale > 0) {
            $result = str_pad($result, $scale + 1, '0', STR_PAD_LEFT);
            $result = substr($result, 0, -$scale) . '.' . substr($result, -$scale);
        }

        return self::normalize($result);
    }

    public static function equals(string $a, string $b): bool
    {
        return self::compare($a, $b) === 0;
    }

    public static function isPositive(string $value): bool
    {
        return self::compare($value, '0') > 0;
    }

    /**
     * Read a money field from a decoded API body: prefer the exact string twin
     * (`amountExact`), else the JSON number. Returns null for anything that is not a
     * finite, non-negative amount (null, bool, array, "1e5", NaN, negative...).
     *
     * @param array<array-key, mixed> $body
     */
    public static function field(array $body, string $name): ?string
    {
        $exact = $body[$name . 'Exact'] ?? null;
        if (\is_string($exact) && self::isPlainDecimal($exact)) {
            return self::normalize($exact);
        }

        return self::fromJsonNumber($body[$name] ?? null);
    }

    /** The shortest decimal string that round-trips to the given JSON number, or null. */
    public static function fromJsonNumber(mixed $value): ?string
    {
        if (\is_int($value)) {
            return $value >= 0 ? (string) $value : null;
        }
        if (!\is_float($value) || !is_finite($value) || $value < 0) {
            return null;
        }
        $candidate = '';
        for ($digits = 1; $digits <= 17; $digits++) {
            $candidate = sprintf('%.' . $digits . 'G', $value);
            if ((float) $candidate === $value) {
                break;
            }
        }
        if (stripos($candidate, 'E') !== false) {
            $candidate = self::expandExponent($candidate);
            if ($candidate === null) {
                return null;
            }
        }
        $candidate = str_contains($candidate, '.') ? rtrim(rtrim($candidate, '0'), '.') : $candidate;

        return self::isPlainDecimal($candidate) ? self::normalize($candidate) : null;
    }

    /** "1.5E-07" -> "0.00000015", "1.2E+20" -> "120000000000000000000"; the digits are kept as they are. */
    private static function expandExponent(string $scientific): ?string
    {
        if (preg_match('/^(\d)(?:\.(\d+))?E([+-]\d+)$/Di', $scientific, $m) !== 1) {
            return null;
        }
        $digits = $m[1] . $m[2];
        $point = 1 + (int) $m[3];
        if ($point <= 0) {
            return '0.' . str_repeat('0', -$point) . $digits;
        }
        if ($point >= \strlen($digits)) {
            return $digits . str_repeat('0', $point - \strlen($digits));
        }

        return substr($digits, 0, $point) . '.' . substr($digits, $point);
    }
}
