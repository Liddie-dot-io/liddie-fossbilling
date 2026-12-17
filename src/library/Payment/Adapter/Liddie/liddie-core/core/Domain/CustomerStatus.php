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
    /** Money was detected and is being confirmed or settled, or Liddie could not be reached right now. */
    case Processing = 'processing';
    /** The payment is open and nothing has been received yet. */
    case AwaitingPayment = 'awaiting_payment';
    /** Part of the amount was received; the payer must send the rest on the payment page. */
    case PartiallyPaid = 'partially_paid';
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

    /**
     * @param string|null $paymentStatus The read-back payment status, used only to tell the
     *     open states apart (nothing received, part received, being confirmed). Any status
     *     that is not a known open one reads as Processing, the cautious wording.
     */
    public static function fromOutcome(Outcome $outcome, ?string $paymentStatus = null): self
    {
        return match ($outcome) {
            Outcome::Fulfil => self::Paid,
            Outcome::Underpaid => self::Underpaid,
            Outcome::Review => self::UnderReview,
            Outcome::Expired => self::Expired,
            Outcome::Cancelled => self::Cancelled,
            Outcome::Pending => match ($paymentStatus) {
                'AWAITING_CURRENCY', 'WAITING' => self::AwaitingPayment,
                'PARTIALLY_PAID' => self::PartiallyPaid,
                default => self::Processing,
            },
        };
    }
}
