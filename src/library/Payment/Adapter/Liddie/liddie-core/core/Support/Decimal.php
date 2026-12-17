<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support;

/**
 * Exact comparison and arithmetic of non-negative decimal amounts held as strings, and
 * their conversion to whole minor units. Money is never compared as floats: a JSON number is first turned into the shortest decimal that
 * round-trips to the same double, then compared digit by digit.
 */
final class Decimal
{
    /** Digits accepted on each side of the point: the input length cap of every method here. */
    public const MAX_DIGITS = 30;

    /** Most decimals toUnits()/fromUnits() handle (ISO 4217 minor units are 0 to 3). */
    public const MAX_UNIT_DECIMALS = 6;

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

    /**
     * Exact difference $a - $b of two plain non-negative decimals, normalized ("10.5" - "0.25"
     * = "10.25", "5" - "5" = "0"). Null when either input is not a plain decimal (at most
     * MAX_DIGITS digits on each side of the point, so the input length is capped) or when $b is
     * greater than $a: a negative amount is never produced.
     */
    public static function subtract(string $a, string $b): ?string
    {
        if (!self::isPlainDecimal($a) || !self::isPlainDecimal($b) || self::compare($a, $b) < 0) {
            return null;
        }
        [$ai, $af] = array_pad(explode('.', self::normalize($a), 2), 2, '');
        [$bi, $bf] = array_pad(explode('.', self::normalize($b), 2), 2, '');
        $scale = max(\strlen($af), \strlen($bf));
        $x = $ai . str_pad($af, $scale, '0');
        $y = str_pad($bi . str_pad($bf, $scale, '0'), \strlen($x), '0', STR_PAD_LEFT);
        $result = '';
        $borrow = 0;
        for ($i = \strlen($x) - 1; $i >= 0; $i--) {
            $digit = (int) $x[$i] - (int) $y[$i] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $result = (string) ($digit + 10 * $borrow) . $result;
        }
        $result = str_pad($result, $scale + 1, '0', STR_PAD_LEFT);

        return self::normalize($scale > 0 ? substr($result, 0, -$scale) . '.' . substr($result, -$scale) : $result);
    }

    /**
     * A plain decimal as whole minor units ("23.456" with 2 decimals: 2346 rounding up for a
     * minimum, 2345 rounding down for a total), or null for anything else. At most 9 whole
     * digits and 18 decimals in, and $decimals from 0 to 6, so the arithmetic never overflows.
     */
    public static function toUnits(string $value, int $decimals, bool $roundUp): ?int
    {
        if ($decimals < 0 || $decimals > self::MAX_UNIT_DECIMALS || preg_match('/^(\d{1,9})(?:\.(\d{1,18}))?$/D', $value, $parts) !== 1) {
            return null;
        }
        $fraction = $parts[2] ?? '';
        $units = (int) $parts[1] * self::scale($decimals) + ($decimals === 0 ? 0 : (int) str_pad(substr($fraction, 0, $decimals), $decimals, '0'));
        if ($roundUp && trim(substr($fraction, $decimals), '0') !== '') {
            $units++;
        }

        return $units;
    }

    /**
     * Whole minor units as the plain figure with exactly $decimals decimals (2346 with 2
     * decimals: "23.46", 5 with 2: "0.05", 23 with 0: "23").
     *
     * @throws \InvalidArgumentException For negative units or decimals outside 0 to 6.
     */
    public static function fromUnits(int $units, int $decimals): string
    {
        if ($units < 0 || $decimals < 0 || $decimals > self::MAX_UNIT_DECIMALS) {
            throw new \InvalidArgumentException('Units must be non-negative and decimals from 0 to 6');
        }
        if ($decimals === 0) {
            return (string) $units;
        }
        $scale = self::scale($decimals);

        return intdiv($units, $scale) . '.' . str_pad((string) ($units % $scale), $decimals, '0', STR_PAD_LEFT);
    }

    /** 10 to the power of $decimals (0 to MAX_UNIT_DECIMALS), as an int. */
    private static function scale(int $decimals): int
    {
        $scale = 1;
        for ($i = 0; $i < $decimals; $i++) {
            $scale *= 10;
        }

        return $scale;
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
