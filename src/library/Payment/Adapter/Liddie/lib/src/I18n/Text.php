<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\I18n;

use LiddieFOSSBilling\Checkout\CodedMinimum;
use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * Every string the adapter shows, as literal msgids passed to FOSSBilling's __trans(), so
 * the platform's translation catalogue (and its extractor) see them.
 *
 * The payer-facing texts follow the shared core's messages (I18n\CustomerMessages) in
 * meaning, worded for a billing platform: the payer pays an INVOICE and cannot add items to
 * it, so "order", "store" and "add items to your order" are never used. Plain ASCII, Liddie
 * glossary words ("payment method", "currency", "minimum"), no glyphs.
 */
final class Text
{
    /**
     * @param string|null $invoiceCurrency The invoice currency (named in the unsupported-currency text).
     * @param CodedMinimum|null $minimum For BELOW_MINIMUM: the figure to quote, already chosen by the caller.
     * @param string|null $coin For BELOW_MINIMUM: the coin the payer picked.
     * @param bool $alternatives Whether the payer can pick another coin on the same page.
     */
    public static function forCreationFailure(PaymentCreationFailed $failure, ?string $invoiceCurrency = null, ?CodedMinimum $minimum = null, ?string $coin = null, bool $alternatives = false): string
    {
        return match ($failure->reason) {
            PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::CONFIGURATION => self::t('This payment method is not available right now. Please choose another payment method.'),
            PaymentCreationFailed::ORDER_NOT_FOUND => self::t('This invoice cannot be found. Please contact support.'),
            PaymentCreationFailed::ORDER_NOT_PAYABLE => self::t('This invoice can no longer be paid. Please contact support.'),
            PaymentCreationFailed::UNSUPPORTED_CURRENCY => self::unsupportedCurrency($invoiceCurrency),
            PaymentCreationFailed::INVALID_AMOUNT => self::t('This invoice total cannot be paid with this payment method. Please choose another payment method.'),
            PaymentCreationFailed::BELOW_MINIMUM => self::belowMinimum($minimum, $coin, $alternatives, $failure->minimumCertain),
            PaymentCreationFailed::ORDER_CHANGED => self::t('This invoice changed after the payment started. Please contact support.'),
            PaymentCreationFailed::TEMPORARY => self::t('The payment could not be started right now. Please try again in a few minutes.'),
            default => self::t('The payment could not be started. Please try again or choose another payment method.'),
        };
    }

    /**
     * The invoice total is below the minimum payment.
     *
     * @param CodedMinimum|null $minimum The figure to quote (exact in the invoice currency when Liddie stated it).
     * @param string|null $coin The coin picked; null when the payer chooses on the Liddie checkout page.
     * @param bool $alternatives Whether other coins can be picked on the same page.
     * @param bool $certain False when the core could only infer the minimum from a code-less refusal.
     */
    public static function belowMinimum(?CodedMinimum $minimum, ?string $coin = null, bool $alternatives = false, bool $certain = true): string
    {
        $next = $alternatives ? self::t('Choose another currency.') : self::t('Please choose another payment method.');
        $replace = [
            ':coin' => $coin === null ? '' : CoinCatalogue::label($coin),
            ':amount' => $minimum?->display() ?? '',
            ':currency' => $minimum->currency ?? '',
        ];
        if (!$certain) {
            $text = $minimum === null
                ? self::t('This invoice total may be below the minimum payment for the selected currency.')
                : self::t('This invoice total may be below the minimum payment for the selected currency (minimum :amount :currency).');

            return strtr($text, $replace) . ' ' . $next;
        }
        $text = match (true) {
            $minimum !== null && $coin !== null => self::t('The minimum payment for :coin is :amount :currency, which is more than this invoice total.'),
            $minimum !== null => self::t('This invoice total is below the minimum payment for this payment method (:amount :currency).'),
            $coin !== null => self::t('This invoice total is below the minimum payment for :coin.'),
            default => self::t('This invoice total is below the minimum payment for this payment method.'),
        };

        return strtr($text, $replace) . ' ' . $next;
    }

    /** Every coin offered is certainly below its minimum: nothing on this page can be paid. */
    public static function allBelowMinimum(?CodedMinimum $lowest): string
    {
        return $lowest === null
            ? self::t('This invoice total is below the minimum payment of every currency offered. Please choose another payment method.')
            : strtr(self::t('This invoice total is below the minimum payment of every currency offered (the lowest is :amount :currency). Please choose another payment method.'), [':amount' => $lowest->display(), ':currency' => $lowest->currency]);
    }

    /** The invoice currency cannot be paid with Liddie (not USD or EUR, or not the account's display currency). */
    public static function unsupportedCurrency(?string $invoiceCurrency): string
    {
        if ($invoiceCurrency === null || preg_match('/^[A-Z]{3}$/D', $invoiceCurrency) !== 1) {
            return self::t('This payment method does not support the currency of this invoice. Please choose another payment method.');
        }

        return strtr(self::t('Crypto payment is not available for invoices in :currency. Please choose another payment method.'), [':currency' => $invoiceCurrency]);
    }

    /** The short minimum shown on a coin tile. */
    public static function tileMinimum(CodedMinimum $minimum): string
    {
        return strtr(self::t('Minimum :amount :currency'), [':amount' => $minimum->display(), ':currency' => $minimum->currency]);
    }

    /**
     * An open payment already received part of the amount.
     *
     * @param string $received Plain decimal received so far.
     * @param string|null $due Plain decimal still due, when it is known.
     */
    public static function partiallyPaid(string $received, ?string $due, string $coin): string
    {
        $symbol = CoinCatalogue::symbol($coin);

        return $due === null
            ? strtr(self::t('Part of your payment was received (:received :coin). Send the rest on the Liddie checkout page before the payment expires.'), [':received' => $received, ':coin' => $symbol])
            : strtr(self::t('Part of your payment was received: :received :coin. Send the remaining :due :coin on the Liddie checkout page before the payment expires.'), [':received' => $received, ':due' => $due, ':coin' => $symbol]);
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

    public static function forStatus(CustomerStatus $status): string
    {
        return match ($status) {
            CustomerStatus::Paid => self::t('Thank you. Your payment was received and this invoice is paid.'),
            CustomerStatus::Processing => self::t('Your payment is being confirmed on the network. The invoice is marked as paid when it is complete.'),
            CustomerStatus::AwaitingPayment => self::t('We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.'),
            CustomerStatus::PartiallyPaid => self::t('Part of your payment was received, but the invoice total is not covered yet. Return to the payment page to send the remaining amount.'),
            CustomerStatus::Underpaid => self::t('Your payment was received but it is less than the invoice total. We will contact you.'),
            CustomerStatus::UnderReview => self::t('Your payment was received and is being reviewed. We will contact you if anything is needed.'),
            CustomerStatus::Expired => self::t('The payment expired before it was completed. You can pay the invoice again.'),
            CustomerStatus::Cancelled => self::t('The payment was cancelled. You can pay the invoice again.'),
            CustomerStatus::Unknown => self::t('We could not find a payment for this invoice.'),
        };
    }

    /** Checkout page texts. */
    public static function checkout(string $key): string
    {
        return match ($key) {
            'title' => self::t('Pay with cryptocurrency'),
            'intro' => self::t('Choose the currency you want to pay with. You will complete the payment on the secure Liddie checkout page.'),
            'intro_hosted' => self::t('You will choose the currency and complete the payment on the secure Liddie checkout page.'),
            'choose' => self::t('Currency'),
            'continue' => self::t('Continue to payment'),
            'redirecting' => self::t('Opening the secure Liddie checkout page.'),
            'resume' => self::t('Your payment for this invoice has already started. Continue it on the Liddie checkout page.'),
            'network_fee' => self::t('The amount shown on the checkout page includes the network fee. Send the exact amount before the payment expires.'),
            'other_currency' => self::t('Choose another currency'),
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
