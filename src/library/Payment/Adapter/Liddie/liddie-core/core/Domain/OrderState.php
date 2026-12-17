<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

/**
 * The order states the core reasons about. Adapters map their platform statuses onto these.
 */
enum OrderState: string
{
    /** Waiting for the payment. A payment can be created and the order can become paid. */
    case Pending = 'pending';
    /** Money arrived but a person must decide (underpaid, repeat deposit, binding mismatch, AML flag). Can still become paid. */
    case OnHold = 'on_hold';
    /** Paid. Terminal for the core: it never moves an order out of this state. */
    case Paid = 'paid';
    /** Any other platform state (cancelled, refunded, completed by hand...). The core never changes it. */
    case Other = 'other';

    /** States from which OrderStore::markPaid() may move the order to Paid. */
    public function canBecomePaid(): bool
    {
        return $this === self::Pending || $this === self::OnHold;
    }
}
