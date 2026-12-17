<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\I18n;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * Every string the adapter shows, as literal msgids passed to FOSSBilling's __trans(), so
 * the platform's translation catalogue (and its extractor) see them.
 *
 * The words of every Liddie concept come from the core term table (I18n\Terms, and the
 * shopper sentences it points at in I18n\CustomerMessages): the payment method title, the
 * coin names, the minimum line, the status words and the payment-state messages. The
 * msgids below repeat those English sources literally (the extractor needs literals), and
 * TermsAdoptionTest asserts that each one is identical to the core value, so this adapter
 * cannot drift to its own wording. Texts the table has no concept for (a closed invoice,
 * the coin switch, an invoice currency Liddie does not take) are written here with the
 * same words. Plain ASCII, no glyphs.
 */
final class Text
{
    /**
     * @param string|null $invoiceCurrency The invoice currency (named in the unsupported-currency text).
     * @param string|null $minimumAmount For BELOW_MINIMUM: the minimum to quote, in $minimumCurrency.
     * @param string|null $minimumCurrency For BELOW_MINIMUM: always the invoice currency (never another one).
     */
    public static function forCreationFailure(PaymentCreationFailed $failure, ?string $invoiceCurrency = null, ?string $minimumAmount = null, ?string $minimumCurrency = null): string
    {
        return match ($failure->reason) {
            PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::CONFIGURATION => self::t('This payment method is not available right now. Please choose another payment method.'),
            PaymentCreationFailed::ORDER_NOT_FOUND => self::t('This invoice cannot be found. Please contact support.'),
            PaymentCreationFailed::ORDER_NOT_PAYABLE => self::t('This invoice can no longer be paid. Please contact support.'),
            PaymentCreationFailed::UNSUPPORTED_CURRENCY => self::unsupportedCurrency($invoiceCurrency),
            PaymentCreationFailed::INVALID_AMOUNT => self::t('This invoice total cannot be paid with this payment method. Please choose another payment method.'),
            PaymentCreationFailed::BELOW_MINIMUM => self::belowMinimum($minimumAmount, $minimumCurrency, $failure->minimumCertain),
            PaymentCreationFailed::ORDER_CHANGED => self::t('This invoice changed after the payment started. Please contact support.'),
            PaymentCreationFailed::TEMPORARY => self::t('The payment could not be started right now. Please try again in a few minutes.'),
            default => self::t('The payment could not be started. Please try again or choose another payment method.'),
        };
    }

    /**
     * The total is below the minimum of the payment method (core shopper messages
     * belowMinimum, belowMinimumWithFigure, possiblyBelowMinimum).
     *
     * @param string|null $amount The minimum, in $currency (the invoice currency), or null when no figure is known.
     * @param bool $certain False when the core could only infer the minimum from a code-less refusal.
     */
    public static function belowMinimum(?string $amount, ?string $currency, bool $certain = true): string
    {
        if (!$certain) {
            return self::t('This amount may be below the minimum for the selected payment method. Choose another payment method or add items to your order.');
        }
        if ($amount === null || $currency === null) {
            return self::t('This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.');
        }
        $figure = Terms::minimumAmount($amount, $currency);
        if ($figure === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return self::t('This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.');
        }

        return sprintf(self::t('This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Choose another payment method or add items to your order.'), $figure, $currency);
    }

    /** The minimum line under a coin ("Minimum 23.00 EUR"); null when the figure is not a positive amount. */
    public static function minimumLine(string $amount, string $currency): ?string
    {
        $figure = Terms::minimumAmount($amount, $currency);
        if ($figure === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return null;
        }

        return sprintf(self::t('Minimum %1$s %2$s'), $figure, $currency);
    }

    /** A coin that cannot be picked and has no minimum figure to explain it. */
    public static function coinUnavailable(): string
    {
        return self::t('Unavailable');
    }

    /** The invoice currency cannot be paid with Liddie (not USD or EUR, or not the account's display currency). */
    public static function unsupportedCurrency(?string $invoiceCurrency): string
    {
        if ($invoiceCurrency === null || preg_match('/^[A-Z]{3}$/D', $invoiceCurrency) !== 1) {
            return self::t('This payment method does not support the currency of this invoice. Please choose another payment method.');
        }

        return strtr(self::t('Crypto payment is not available for invoices in :currency. Please choose another payment method.'), [':currency' => $invoiceCurrency]);
    }

    /**
     * An open payment already received part of the amount: the core's partially-paid
     * message, then what was received and what is still due.
     *
     * @param string $received Plain decimal received so far.
     * @param string|null $due Plain decimal still due, when it is known.
     */
    public static function partiallyPaid(string $received, ?string $due, string $coin): string
    {
        $symbol = CoinCatalogue::symbol($coin);
        $figures = $due === null
            ? strtr(self::t('Received: :received :coin.'), [':received' => $received, ':coin' => $symbol])
            : strtr(self::t('Received: :received :coin. Remaining: :due :coin.'), [':received' => $received, ':due' => $due, ':coin' => $symbol]);

        return self::forStatus(CustomerStatus::PartiallyPaid) . ' ' . $figures;
    }

    /** The previous payment of the invoice was closed and a new one was started. */
    public static function previousPaymentClosed(): string
    {
        return self::t('Your previous payment for this invoice is no longer open (it expired or was cancelled), so a new payment was started. Do not send funds to the address of the previous payment.');
    }

    /** The confirm step shown before an open, unfunded payment in another coin is cancelled. */
    public static function switchWarning(string $openCoin): string
    {
        return str_replace(':coin', CoinCatalogue::label($openCoin), self::t('A payment in :coin is already open for this invoice. If you have already sent :coin, do not switch: continue that payment. Switching cancels it.'));
    }

    public static function switchKeep(string $openCoin): string
    {
        return str_replace(':coin', CoinCatalogue::label($openCoin), self::t('Continue the payment in :coin'));
    }

    public static function switchConfirm(string $newCoin): string
    {
        return str_replace(':coin', CoinCatalogue::label($newCoin), self::t('Cancel it and pay in :coin'));
    }

    /** The payment-state message of the core term table (Terms::shopperMessages()). */
    public static function forStatus(CustomerStatus $status): string
    {
        return match ($status) {
            CustomerStatus::Paid => self::t('Thank you. Your payment was received and your order is confirmed.'),
            CustomerStatus::Processing => self::t('Your payment is being confirmed on the network. This page will update when it is complete.'),
            CustomerStatus::AwaitingPayment => self::t('We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.'),
            CustomerStatus::PartiallyPaid => self::t('Part of your payment was received, but the order total is not covered yet. Return to the payment page to send the remaining amount.'),
            CustomerStatus::Underpaid => self::t('Your payment was received but it is less than the order total. The store will contact you.'),
            CustomerStatus::UnderReview => self::t('Your payment was received and is being reviewed by the store.'),
            CustomerStatus::Expired => self::t('The payment expired before it was completed. You can pay the order again.'),
            CustomerStatus::Cancelled => self::t('The payment was cancelled. You can pay the order again.'),
            CustomerStatus::Unknown => self::t('We could not find a payment for this order.'),
        };
    }

    /** The short status word of the core term table (Terms::statusLabel()), for the admin page. */
    public static function statusLabel(CustomerStatus $status): string
    {
        return match ($status) {
            CustomerStatus::Paid => self::t('Paid'),
            CustomerStatus::Processing => self::t('Confirming'),
            CustomerStatus::AwaitingPayment => self::t('Awaiting payment'),
            CustomerStatus::PartiallyPaid => self::t('Partially paid'),
            CustomerStatus::Underpaid => self::t('Underpaid'),
            CustomerStatus::UnderReview => self::t('Under review'),
            CustomerStatus::Expired => self::t('Expired'),
            CustomerStatus::Cancelled => self::t('Cancelled'),
            CustomerStatus::Unknown => self::t('Payment not found'),
        };
    }

    /** Checkout page texts. */
    public static function checkout(string $key): string
    {
        return match ($key) {
            'title' => self::t('Pay with crypto'),
            'intro' => self::t('Choose the coin you want to pay with. You will complete the payment on the secure Liddie checkout page.'),
            'intro_hosted' => self::t('You will choose the coin and complete the payment on the secure Liddie checkout page.'),
            'choose' => self::t('Choose a coin'),
            'continue' => self::t('Continue to payment'),
            'redirecting' => self::t('Opening the secure Liddie checkout page.'),
            'resume' => self::t('Your payment for this invoice has already started. Continue it on the Liddie checkout page.'),
            'network_fee' => self::t('The amount shown on the checkout page includes the network fee. Send the exact amount before the payment expires.'),
            'other_currency' => self::t('Choose another coin'),
            'secured' => self::t('Payments are processed by Liddie.'),
            'invoice_total' => self::t('Invoice total'),
            default => throw new \InvalidArgumentException('Unknown checkout text'),
        };
    }

    public static function t(string $msgid): string
    {
        if (!\function_exists('__trans')) {
            return $msgid;
        }
        return __trans($msgid);
    }
}
