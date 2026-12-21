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
 * Every sentence that names what the payer pays exists twice: with Terms::ORDER (stores:
 * WooCommerce, PrestaShop, OpenCart) and with Terms::INVOICE (FOSSBilling). An adapter picks
 * its PayerContext once and asks forRefusal(), belowMinimum() and forStatus() for the
 * sentence (on a return or status page ReturnView::message(), which passes forStatus() the
 * $paymentOffered flag from mayOfferPayment(); a direct forStatus() call must pass false
 * whenever the page shows no payment step); the order variants keep the names they shipped with, the invoice variants end in
 * _INVOICE. An invoice sentence never says "order" and never "the store" (a billing system
 * has none): the payer contacts support.
 *
 * Platform extractors (WordPress makepot, PrestaShop, OpenCart language files,
 * FOSSBilling) need literal strings in the adapter source: an adapter repeats these
 * texts literally, and its test asserts they are identical to the values returned here.
 */
final class CustomerMessages
{
    public const NOT_AVAILABLE = 'This payment method is not available right now. Please choose another payment method.';
    public const ORDER_NOT_PAYABLE = 'This order cannot be paid. Please contact the store.';
    public const INVOICE_NOT_PAYABLE = 'This invoice cannot be paid. Please contact support.';
    public const UNSUPPORTED_CURRENCY = 'This payment method does not support the currency of this order. Please choose another payment method.';
    public const UNSUPPORTED_CURRENCY_INVOICE = 'This payment method does not support the currency of this invoice. Please choose another payment method.';
    /**
     * The unsupported-currency sentence that names the currency, for an adapter that knows the
     * order or invoice currency before (or instead of) asking Liddie: %s is the ISO 4217 code,
     * for example "This payment method is not available for orders in GBP." Prefer it to
     * UNSUPPORTED_CURRENCY whenever the code is known; see unsupportedCurrencyIn().
     */
    public const UNSUPPORTED_CURRENCY_NAMED = 'This payment method is not available for orders in %s. Please choose another payment method.';
    public const UNSUPPORTED_CURRENCY_NAMED_INVOICE = 'This payment method is not available for invoices in %s. Please choose another payment method.';
    public const INVALID_AMOUNT = 'This order total cannot be paid with this payment method. Please choose another payment method.';
    public const INVALID_AMOUNT_INVOICE = 'This invoice total cannot be paid with this payment method. Please choose another payment method.';

    /*
     * Below the minimum. "For the selected payment method" when the payer chose a coin; "to
     * pay with crypto" when the payer picks the coin on Liddie (no coin chosen yet: the lowest
     * minimum of all coins applies). The order variants also suggest adding items; an invoice
     * cannot grow. belowMinimum() picks the right one.
     */
    public const BELOW_MINIMUM = 'This amount is below the minimum for the selected payment method. Please choose another payment method or add items to your order.';
    public const BELOW_MINIMUM_ANY_COIN = 'This amount is below the minimum to pay with crypto. Please choose another payment method or add items to your order.';
    public const BELOW_MINIMUM_INVOICE = 'This amount is below the minimum for the selected payment method. Please choose another payment method.';
    public const BELOW_MINIMUM_ANY_COIN_INVOICE = 'This amount is below the minimum to pay with crypto. Please choose another payment method.';
    /**
     * %1$s is the minimum with the ISO 4217 decimals of its currency, rounded up
     * (Terms::minimumAmount(): "23.00" EUR, "2300" JPY, "5.000" KWD), %2$s its ISO currency (the
     * order currency when Liddie stated it, see PaymentCreationFailed::minimumFigure()).
     * Preferred over the USD-only text. Every _WITH_FIGURE variant has the same placeholders.
     */
    public const BELOW_MINIMUM_WITH_FIGURE = 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Please choose another payment method or add items to your order.';
    public const BELOW_MINIMUM_ANY_COIN_WITH_FIGURE = 'This amount is below the minimum to pay with crypto (minimum %1$s %2$s). Please choose another payment method or add items to your order.';
    public const BELOW_MINIMUM_WITH_FIGURE_INVOICE = 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Please choose another payment method.';
    public const BELOW_MINIMUM_ANY_COIN_WITH_FIGURE_INVOICE = 'This amount is below the minimum to pay with crypto (minimum %1$s %2$s). Please choose another payment method.';
    /** %s is the minimum in USD, formatted by the adapter. Kept for adapters not yet on BELOW_MINIMUM_WITH_FIGURE. */
    public const BELOW_MINIMUM_WITH_AMOUNT = 'This amount is below the minimum for the selected payment method (%s USD). Please choose another payment method or add items to your order.';
    /** A code-less refusal that only probably means the minimum (EUR total inside the rate band). */
    public const POSSIBLY_BELOW_MINIMUM = 'This amount may be below the minimum for the selected payment method. Please choose another payment method or add items to your order.';
    public const POSSIBLY_BELOW_MINIMUM_ANY_COIN = 'This amount may be below the minimum to pay with crypto. Please choose another payment method or add items to your order.';
    public const POSSIBLY_BELOW_MINIMUM_INVOICE = 'This amount may be below the minimum for the selected payment method. Please choose another payment method.';
    public const POSSIBLY_BELOW_MINIMUM_ANY_COIN_INVOICE = 'This amount may be below the minimum to pay with crypto. Please choose another payment method.';
    /** %s is the minimum in USD, formatted by the adapter. */
    public const POSSIBLY_BELOW_MINIMUM_WITH_AMOUNT = 'This amount may be below the minimum for the selected payment method (%s USD). Please choose another payment method or add items to your order.';

    public const ORDER_CHANGED = 'Your order changed after the payment started. Please contact the store.';
    public const INVOICE_CHANGED = 'This invoice changed after the payment started. Please contact support.';
    public const TEMPORARY = 'The payment could not be started right now. Please try again in a few minutes.';
    public const REJECTED = 'The payment could not be started. Please try again or choose another payment method.';

    /** Shown to the payer while the plugin runs in the sandbox (also Terms::TEST_MODE_NOTICE). */
    public const TEST_MODE = 'Test mode: no real money is moved.';

    public const STATUS_PAID = 'Thank you. Your payment was received and your order is confirmed.';
    public const STATUS_PAID_INVOICE = 'Thank you. Your payment was received and your invoice is paid.';
    public const STATUS_PROCESSING = 'Your payment is being confirmed on the network. This page will update when it is complete.';
    public const STATUS_AWAITING_PAYMENT = 'We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.';
    /** For a page that already offers the Liddie checkout page (no "return to"). */
    public const STATUS_AWAITING_PAYMENT_ON_PAYMENT_PAGE = 'We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise complete it on the Liddie checkout page.';
    public const STATUS_PARTIALLY_PAID = 'Part of your payment was received, but the order total is not covered yet. Return to the payment page to send the remaining amount.';
    public const STATUS_PARTIALLY_PAID_INVOICE = 'Part of your payment was received, but the invoice total is not covered yet. Return to the payment page to send the remaining amount.';
    public const STATUS_PARTIALLY_PAID_ON_PAYMENT_PAGE = 'Part of your payment was received, but the order total is not covered yet. Send the remaining amount from the Liddie checkout page.';
    public const STATUS_PARTIALLY_PAID_INVOICE_ON_PAYMENT_PAGE = 'Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.';
    public const STATUS_UNDERPAID = 'Your payment was received but it is less than the order total. The store will contact you.';
    public const STATUS_UNDERPAID_INVOICE = 'Your payment was received but it is less than the invoice total. Support will contact you.';
    public const STATUS_UNDER_REVIEW = 'Your payment was received and is being reviewed by the store.';
    public const STATUS_UNDER_REVIEW_INVOICE = 'Your payment was received and is being reviewed by support.';
    public const STATUS_EXPIRED = 'The payment expired before it was completed. You can pay the order again.';
    public const STATUS_EXPIRED_INVOICE = 'The payment expired before it was completed. You can pay the invoice again.';
    public const STATUS_CANCELLED = 'The payment was cancelled. You can pay the order again.';
    public const STATUS_CANCELLED_INVOICE = 'The payment was cancelled. You can pay the invoice again.';
    /**
     * Expired or cancelled, on a platform that closes the order when its payment ends with
     * nothing received (Port\ClosesUnpaidOrders, for example OpenCart): the order cannot be
     * paid again, only placed again from the cart. Order context only (an invoice is never
     * closed this way).
     */
    public const STATUS_EXPIRED_ORDER_CLOSED = 'The payment expired before it was completed, so the order was closed. To buy these items, place a new order from your cart.';
    public const STATUS_CANCELLED_ORDER_CLOSED = 'The payment was cancelled, so the order was closed. To buy these items, place a new order from your cart.';
    /**
     * Shown above the status sentence when Liddie could not be read just now and the status is
     * the last one the plugin stored (Service\ReturnView::$readFailed). No payment step is
     * offered on that page. Same sentence in both contexts (it names neither noun).
     */
    public const STATUS_LAST_CONFIRMED = 'We could not check your payment just now. This is its last confirmed status.';
    /*
     * The status sentences for a page that offers NO payment step (ReturnView::mayOfferPayment()
     * false, for example after a failed read): they never promise an action the page does not
     * offer ("pay again", "return to the payment page"); the payer is asked to check again.
     * forStatus() with $paymentOffered false picks them. The expired and cancelled ones name
     * neither noun, so one sentence serves both contexts.
     */
    public const STATUS_AWAITING_PAYMENT_CHECK_AGAIN = 'We have not received your payment yet. If you already sent it, please check again in a moment.';
    public const STATUS_PARTIALLY_PAID_CHECK_AGAIN = 'Part of your payment was received, but the order total is not covered yet. Please check again in a moment before you send the remaining amount.';
    public const STATUS_PARTIALLY_PAID_CHECK_AGAIN_INVOICE = 'Part of your payment was received, but the invoice total is not covered yet. Please check again in a moment before you send the remaining amount.';
    public const STATUS_EXPIRED_CHECK_AGAIN = 'The payment expired before it was completed. Please check again in a moment.';
    public const STATUS_CANCELLED_CHECK_AGAIN = 'The payment was cancelled. Please check again in a moment.';
    public const STATUS_UNKNOWN = 'We could not find a payment for this order.';
    public const STATUS_UNKNOWN_INVOICE = 'We could not find a payment for this invoice.';

    /**
     * The English source string for a PaymentCreationFailed reason in the order context with a
     * coin chosen (the 0.3.0 behaviour). Prefer forRefusal(), which also knows the context and
     * whether a coin was chosen.
     */
    public static function forCreationFailure(PaymentCreationFailed $failure): string
    {
        // Any non-null ticker: a coin was chosen.
        return self::forRefusal($failure, PayerContext::Order, Terms::COIN);
    }

    /**
     * The English source string for a PaymentCreationFailed reason.
     *
     * @param string|null $ticker The coin the payment was requested in; null when the payer picks
     *     the coin on Liddie (a below-minimum refusal then says "to pay with crypto").
     */
    public static function forRefusal(PaymentCreationFailed $failure, PayerContext $context, ?string $ticker): string
    {
        $invoice = $context === PayerContext::Invoice;

        return match ($failure->reason) {
            PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::CONFIGURATION => self::NOT_AVAILABLE,
            PaymentCreationFailed::ORDER_NOT_FOUND, PaymentCreationFailed::ORDER_NOT_PAYABLE => $invoice ? self::INVOICE_NOT_PAYABLE : self::ORDER_NOT_PAYABLE,
            PaymentCreationFailed::UNSUPPORTED_CURRENCY => $invoice ? self::UNSUPPORTED_CURRENCY_INVOICE : self::UNSUPPORTED_CURRENCY,
            PaymentCreationFailed::INVALID_AMOUNT => $invoice ? self::INVALID_AMOUNT_INVOICE : self::INVALID_AMOUNT,
            PaymentCreationFailed::BELOW_MINIMUM => self::belowMinimum($ticker, $failure->minimumCertain, false, $context),
            PaymentCreationFailed::ORDER_CHANGED => $invoice ? self::INVOICE_CHANGED : self::ORDER_CHANGED,
            PaymentCreationFailed::TEMPORARY => self::TEMPORARY,
            default => self::REJECTED,
        };
    }

    /**
     * The unsupported-currency sentence that names the currency (%s: the ISO 4217 code) for
     * the context. The adapter translates this msgid and formats it with the code; a code
     * that is not three letters must not be formatted in (use forRefusal() instead).
     */
    public static function unsupportedCurrencyIn(PayerContext $context = PayerContext::Order): string
    {
        return $context === PayerContext::Invoice ? self::UNSUPPORTED_CURRENCY_NAMED_INVOICE : self::UNSUPPORTED_CURRENCY_NAMED;
    }

    /**
     * The below-minimum sentence for a checkout coin ($ticker null: the payer picks the coin
     * on Liddie), whether Liddie said so for certain, whether a figure is quoted (then %1$s
     * %2$s as in BELOW_MINIMUM_WITH_FIGURE; an uncertain refusal never quotes one) and the
     * context.
     */
    public static function belowMinimum(?string $ticker, bool $certain = true, bool $withFigure = false, PayerContext $context = PayerContext::Order): string
    {
        $variant = ($ticker === null ? 'any' : 'coin') . '|' . $context->value;
        if (!$certain) {
            return match ($variant) {
                'coin|order' => self::POSSIBLY_BELOW_MINIMUM,
                'coin|invoice' => self::POSSIBLY_BELOW_MINIMUM_INVOICE,
                'any|order' => self::POSSIBLY_BELOW_MINIMUM_ANY_COIN,
                default => self::POSSIBLY_BELOW_MINIMUM_ANY_COIN_INVOICE,
            };
        }
        if ($withFigure) {
            return match ($variant) {
                'coin|order' => self::BELOW_MINIMUM_WITH_FIGURE,
                'coin|invoice' => self::BELOW_MINIMUM_WITH_FIGURE_INVOICE,
                'any|order' => self::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE,
                default => self::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE_INVOICE,
            };
        }

        return match ($variant) {
            'coin|order' => self::BELOW_MINIMUM,
            'coin|invoice' => self::BELOW_MINIMUM_INVOICE,
            'any|order' => self::BELOW_MINIMUM_ANY_COIN,
            default => self::BELOW_MINIMUM_ANY_COIN_INVOICE,
        };
    }

    /**
     * The payment-state sentence the payer reads after returning from the Liddie checkout.
     *
     * @param bool $onPaymentPage True when the page that shows it already offers the Liddie
     *     checkout page (an invoice page with its pay button): the open states then never say
     *     "return to the payment page".
     * @param bool $orderClosed True when the platform closed the order because this payment
     *     ended unpaid (Port\ClosesUnpaidOrders): Expired and Cancelled then say the order was
     *     closed and must be placed again. Ignored in the invoice context. ReturnView::message()
     *     never passes it after a failed read (the _CHECK_AGAIN sentence wins there).
     * @param bool $paymentOffered False when the page offers no payment step (ReturnView::
     *     mayOfferPayment() false, for example after a failed read): Awaiting payment, Partially
     *     paid, Expired and Cancelled then use their _CHECK_AGAIN sentence, which promises no
     *     action the page does not offer. ReturnView::message() passes it for the adapter.
     */
    public static function forStatus(CustomerStatus $status, PayerContext $context = PayerContext::Order, bool $onPaymentPage = false, bool $orderClosed = false, bool $paymentOffered = true): string
    {
        $invoice = $context === PayerContext::Invoice;
        if ($orderClosed && !$invoice) {
            if ($status === CustomerStatus::Expired) {
                return self::STATUS_EXPIRED_ORDER_CLOSED;
            }
            if ($status === CustomerStatus::Cancelled) {
                return self::STATUS_CANCELLED_ORDER_CLOSED;
            }
        }
        if (!$paymentOffered) {
            $checkAgain = match ($status) {
                CustomerStatus::AwaitingPayment => self::STATUS_AWAITING_PAYMENT_CHECK_AGAIN,
                CustomerStatus::PartiallyPaid => $invoice ? self::STATUS_PARTIALLY_PAID_CHECK_AGAIN_INVOICE : self::STATUS_PARTIALLY_PAID_CHECK_AGAIN,
                CustomerStatus::Expired => self::STATUS_EXPIRED_CHECK_AGAIN,
                CustomerStatus::Cancelled => self::STATUS_CANCELLED_CHECK_AGAIN,
                default => null,
            };
            if ($checkAgain !== null) {
                return $checkAgain;
            }
        }

        return match ($status) {
            CustomerStatus::Paid => $invoice ? self::STATUS_PAID_INVOICE : self::STATUS_PAID,
            CustomerStatus::Processing => self::STATUS_PROCESSING,
            CustomerStatus::AwaitingPayment => $onPaymentPage ? self::STATUS_AWAITING_PAYMENT_ON_PAYMENT_PAGE : self::STATUS_AWAITING_PAYMENT,
            CustomerStatus::PartiallyPaid => match (true) {
                $invoice && $onPaymentPage => self::STATUS_PARTIALLY_PAID_INVOICE_ON_PAYMENT_PAGE,
                $invoice => self::STATUS_PARTIALLY_PAID_INVOICE,
                $onPaymentPage => self::STATUS_PARTIALLY_PAID_ON_PAYMENT_PAGE,
                default => self::STATUS_PARTIALLY_PAID,
            },
            CustomerStatus::Underpaid => $invoice ? self::STATUS_UNDERPAID_INVOICE : self::STATUS_UNDERPAID,
            CustomerStatus::UnderReview => $invoice ? self::STATUS_UNDER_REVIEW_INVOICE : self::STATUS_UNDER_REVIEW,
            CustomerStatus::Expired => $invoice ? self::STATUS_EXPIRED_INVOICE : self::STATUS_EXPIRED,
            CustomerStatus::Cancelled => $invoice ? self::STATUS_CANCELLED_INVOICE : self::STATUS_CANCELLED,
            CustomerStatus::Unknown => $invoice ? self::STATUS_UNKNOWN_INVOICE : self::STATUS_UNKNOWN,
        };
    }
}
