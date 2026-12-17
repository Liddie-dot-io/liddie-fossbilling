<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Settings;

/**
 * The only form in which a stored key or secret may reach an admin page. The mask keeps
 * the public prefix and the last 4 characters, so the merchant can tell keys apart,
 * and is never a valid key: submitting it back means "keep the stored value".
 */
final class SecretMask
{
    public const FILLER = '****************';

    public static function mask(#[\SensitiveParameter] string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        $prefix = '';
        if (preg_match('/^lid_(?:test|live)_/', $secret, $m) === 1) {
            $prefix = $m[0];
        }
        $rest = substr($secret, \strlen($prefix));

        return $prefix . self::FILLER . (\strlen($rest) > 12 ? substr($rest, -4) : '');
    }

    /** True when the submitted value is a mask (or empty): keep what is stored. */
    public static function isUnchanged(string $submitted): bool
    {
        return $submitted === '' || str_contains($submitted, self::FILLER);
    }
}
