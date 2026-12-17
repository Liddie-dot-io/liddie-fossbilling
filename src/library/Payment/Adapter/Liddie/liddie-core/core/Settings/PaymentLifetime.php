<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Settings;

/**
 * The payment lifetime setting. Every plugin asks the merchant for it in ONE unit, whole
 * minutes (Terms::PAYMENT_LIFETIME_LABEL), from MIN_MINUTES to MAX_MINUTES, empty for the
 * Liddie default. The API takes seconds (Settings::$expiresInSeconds, `expiresIn`), so the
 * adapters store seconds and convert only at the form, through this class:
 *
 * - formToSeconds(): the posted minutes to the seconds string SettingsValidator takes
 *   (FIELD_EXPIRES_IN), '' for the default, null when the input is not valid;
 * - toMinutes(): a stored seconds value to the minutes shown in the form;
 * - normalizeSeconds(): the one-time migration of a value saved in seconds by an older
 *   version (any whole number of seconds) to whole minutes within the bounds.
 */
final class PaymentLifetime
{
    /** One minute: the API floor (Settings::MIN_EXPIRES_IN, 60 seconds). */
    public const MIN_MINUTES = 1;
    /** 48 hours: the API ceiling (Settings::MAX_EXPIRES_IN, 172800 seconds). */
    public const MAX_MINUTES = 2880;

    private const SECONDS_PER_MINUTE = 60;

    /** Whether $minutes is a lifetime the merchant may set. */
    public static function isValidMinutes(int $minutes): bool
    {
        return $minutes >= self::MIN_MINUTES && $minutes <= self::MAX_MINUTES;
    }

    /**
     * Minutes to the seconds the API takes.
     *
     * @throws \InvalidArgumentException When $minutes is out of bounds.
     */
    public static function toSeconds(int $minutes): int
    {
        if (!self::isValidMinutes($minutes)) {
            throw new \InvalidArgumentException('The payment lifetime must be between 1 and 2880 minutes');
        }

        return $minutes * self::SECONDS_PER_MINUTE;
    }

    /**
     * The posted form value (minutes, digits only, surrounding spaces ignored) as the seconds
     * string of SettingsValidator::FIELD_EXPIRES_IN: '' for an empty field (the Liddie
     * default), null for anything else that is not a whole number of minutes within the
     * bounds (signs, decimals, exponents, leading "+", over-long input).
     */
    public static function formToSeconds(mixed $posted): ?string
    {
        if (\is_int($posted)) {
            $posted = (string) $posted;
        }
        if (!\is_string($posted)) {
            return null;
        }
        $raw = trim($posted);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^\d{1,4}$/D', $raw) !== 1 || !self::isValidMinutes((int) $raw)) {
            return null;
        }

        return (string) self::toSeconds((int) $raw);
    }

    /**
     * A stored seconds value as the whole minutes shown in the form (null: the Liddie
     * default). A value that is not a multiple of 60 (saved in seconds by an older version)
     * is rounded to the nearest minute, half up, then kept within the bounds.
     */
    public static function toMinutes(?int $seconds): ?int
    {
        if ($seconds === null) {
            return null;
        }
        if ($seconds <= 0) {
            return null;
        }
        $minutes = intdiv($seconds + intdiv(self::SECONDS_PER_MINUTE, 2), self::SECONDS_PER_MINUTE);

        return max(self::MIN_MINUTES, min(self::MAX_MINUTES, $minutes));
    }

    /**
     * The migration of a stored seconds value to whole minutes: the seconds of toMinutes(),
     * so what the minutes form shows is exactly what is sent. Null (and anything not
     * positive) stays the Liddie default.
     */
    public static function normalizeSeconds(?int $seconds): ?int
    {
        $minutes = self::toMinutes($seconds);

        return $minutes === null ? null : $minutes * self::SECONDS_PER_MINUTE;
    }
}
