<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;

/**
 * Liddie refuses callback URLs that are not HTTPS in production or that point to an
 * internal address, and a refused URL fails the whole payment creation. The core only
 * sends a return URL that can pass, and otherwise relies on the webhook and the
 * reconcile (the payer can still come back through the store's order page).
 */
final class ReturnUrlPolicy
{
    public static function isSendable(string $url, Environment $environment): bool
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && $environment === Environment::Sandbox)) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || !str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
                && !self::isSharedAddressSpace($host);
        }

        return true;
    }

    /** 100.64.0.0/10 (carrier-grade NAT), which FILTER_FLAG_NO_PRIV_RANGE does not cover. */
    private static function isSharedAddressSpace(string $ip): bool
    {
        $long = ip2long($ip);

        return $long !== false && ($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000);
    }
}
