<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

/**
 * What the payer is told after returning from the hosted checkout. Adapters translate
 * these codes with their platform's i18n; the core returns no customer text.
 */
enum CustomerStatus: string
{
    /** The order is paid. */
    case Paid = 'paid';
    /** A payment exists but is not final (waiting, confirming, settling), or Liddie could not be reached right now. */
    case Processing = 'processing';
    /** Money arrived but less than the order total; the merchant will contact the payer. */
    case Underpaid = 'underpaid';
    /** Money arrived and the merchant is reviewing it. */
    case UnderReview = 'under_review';
    /** The payment expired before it was paid; the payer may pay again. */
    case Expired = 'expired';
    /** The payment was cancelled; the payer may pay again. */
    case Cancelled = 'cancelled';
    /** The order has no Liddie payment or is not in a payable state. */
    case Unknown = 'unknown';

    public static function fromOutcome(Outcome $outcome): self
    {
        return match ($outcome) {
            Outcome::Fulfil => self::Paid,
            Outcome::Underpaid => self::Underpaid,
            Outcome::Review => self::UnderReview,
            Outcome::Expired => self::Expired,
            Outcome::Cancelled => self::Cancelled,
            Outcome::Pending => self::Processing,
        };
    }
}
