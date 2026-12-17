<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * The canonical English source strings shown to the payer. They are the msgids every
 * adapter passes through its platform's translation function, so all four plugins say
 * the same thing with the Liddie glossary words. They never carry an internal error, a
 * provider name, a key or an HTTP status.
 *
 * Platform extractors (WordPress makepot, PrestaShop, OpenCart language files,
 * FOSSBilling) need literal strings in the adapter source: an adapter repeats these
 * texts literally, and its test asserts they are identical to the values returned here.
 */
final class CustomerMessages
{
    public const NOT_AVAILABLE = 'This payment method is not available right now. Please choose another payment method.';
    public const ORDER_NOT_PAYABLE = 'This order cannot be paid. Please contact the store.';
    public const UNSUPPORTED_CURRENCY = 'This payment method does not support the currency of this order.';
    public const INVALID_AMOUNT = 'This order total cannot be paid with this payment method.';
    public const BELOW_MINIMUM = 'This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.';
    /**
     * %1$s is the minimum with the ISO 4217 decimals of its currency, rounded up
     * (Terms::minimumAmount(): "23.00" EUR, "2300" JPY, "5.000" KWD), %2$s its ISO currency (the
     * order currency when Liddie stated it, see PaymentCreationFailed::minimumFigure()).
     * Preferred over the USD-only text.
     */
    public const BELOW_MINIMUM_WITH_FIGURE = 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Choose another payment method or add items to your order.';
    /** %s is the minimum in USD, formatted by the adapter. Kept for adapters not yet on BELOW_MINIMUM_WITH_FIGURE. */
    public const BELOW_MINIMUM_WITH_AMOUNT = 'This amount is below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.';
    /** A code-less refusal that only probably means the minimum (EUR total inside the rate band). */
    public const POSSIBLY_BELOW_MINIMUM = 'This amount may be below the minimum for the selected payment method. Choose another payment method or add items to your order.';
    /** %s is the minimum in USD, formatted by the adapter. */
    public const POSSIBLY_BELOW_MINIMUM_WITH_AMOUNT = 'This amount may be below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.';
    public const ORDER_CHANGED = 'Your order changed after the payment started. Please contact the store.';
    public const TEMPORARY = 'The payment could not be started right now. Please try again in a few minutes.';
    public const REJECTED = 'The payment could not be started. Please try again or choose another payment method.';

    public const STATUS_PAID = 'Thank you. Your payment was received and your order is confirmed.';
    public const STATUS_PROCESSING = 'Your payment is being confirmed on the network. This page will update when it is complete.';
    public const STATUS_AWAITING_PAYMENT = 'We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.';
    public const STATUS_PARTIALLY_PAID = 'Part of your payment was received, but the order total is not covered yet. Return to the payment page to send the remaining amount.';
    public const STATUS_UNDERPAID = 'Your payment was received but it is less than the order total. The store will contact you.';
    public const STATUS_UNDER_REVIEW = 'Your payment was received and is being reviewed by the store.';
    public const STATUS_EXPIRED = 'The payment expired before it was completed. You can pay the order again.';
    public const STATUS_CANCELLED = 'The payment was cancelled. You can pay the order again.';
    public const STATUS_UNKNOWN = 'We could not find a payment for this order.';

    /** The English source string for a PaymentCreationFailed reason. */
    public static function forCreationFailure(PaymentCreationFailed $failure): string
    {
        return match ($failure->reason) {
            PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::CONFIGURATION => self::NOT_AVAILABLE,
            PaymentCreationFailed::ORDER_NOT_FOUND, PaymentCreationFailed::ORDER_NOT_PAYABLE => self::ORDER_NOT_PAYABLE,
            PaymentCreationFailed::UNSUPPORTED_CURRENCY => self::UNSUPPORTED_CURRENCY,
            PaymentCreationFailed::INVALID_AMOUNT => self::INVALID_AMOUNT,
            PaymentCreationFailed::BELOW_MINIMUM => $failure->minimumCertain ? self::BELOW_MINIMUM : self::POSSIBLY_BELOW_MINIMUM,
            PaymentCreationFailed::ORDER_CHANGED => self::ORDER_CHANGED,
            PaymentCreationFailed::TEMPORARY => self::TEMPORARY,
            default => self::REJECTED,
        };
    }

    public static function forStatus(CustomerStatus $status): string
    {
        return match ($status) {
            CustomerStatus::Paid => self::STATUS_PAID,
            CustomerStatus::Processing => self::STATUS_PROCESSING,
            CustomerStatus::AwaitingPayment => self::STATUS_AWAITING_PAYMENT,
            CustomerStatus::PartiallyPaid => self::STATUS_PARTIALLY_PAID,
            CustomerStatus::Underpaid => self::STATUS_UNDERPAID,
            CustomerStatus::UnderReview => self::STATUS_UNDER_REVIEW,
            CustomerStatus::Expired => self::STATUS_EXPIRED,
            CustomerStatus::Cancelled => self::STATUS_CANCELLED,
            CustomerStatus::Unknown => self::STATUS_UNKNOWN,
        };
    }
}
