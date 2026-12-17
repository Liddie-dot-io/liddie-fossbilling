<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

use LiddieFOSSBilling\Vendor\Liddie\Fulfillment;

/**
 * What the core decided about one payment of one order.
 */
enum Outcome: string
{
    /** Settled and fully paid: the order becomes paid (once). */
    case Fulfil = 'fulfil';
    /** Settled but short: money received, the order is held and NOT fulfilled. */
    case Underpaid = 'underpaid';
    /** Money outside the normal flow or a binding mismatch: held for a person. Never fulfilled automatically. */
    case Review = 'review';
    /** Expired before it was fully paid. Not final: a late deposit can still settle it. */
    case Expired = 'expired';
    /** Cancelled (or failed) before anything was paid. */
    case Cancelled = 'cancelled';
    /** Not final yet. */
    case Pending = 'pending';

    public static function fromFulfillment(string $decision): self
    {
        return match ($decision) {
            Fulfillment::FULFIL => self::Fulfil,
            Fulfillment::UNDERPAID => self::Underpaid,
            Fulfillment::REVIEW => self::Review,
            Fulfillment::EXPIRED => self::Expired,
            Fulfillment::CANCELLED => self::Cancelled,
            Fulfillment::PENDING => self::Pending,
            default => self::Review,
        };
    }
}
