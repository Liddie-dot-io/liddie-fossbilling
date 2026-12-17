<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

/**
 * The per-install store id. It is written into every payment's metadata so a payment
 * created by another store on the same Liddie account (or by the dashboard) is never
 * matched to an order of this store, and it scopes the idempotency key.
 */
final class StoreId
{
    public static function generate(): string
    {
        return 'st-' . bin2hex(random_bytes(12));
    }

    public static function isValid(string $storeId): bool
    {
        return preg_match('/^[a-z0-9-]{8,64}$/D', $storeId) === 1;
    }
}
