<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\I18n;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * Every string the adapter shows, as literal msgids passed to FOSSBilling's __trans(), so
 * the platform's translation catalogue (and its extractor) see them. The payer-facing
 * texts are the canonical strings of the shared core (I18n\CustomerMessages); a unit test
 * asserts they are identical. Plain ASCII, Liddie glossary words, no glyphs.
 */
final class Text
{
    /**
     * @param string|null $invoiceCurrency The invoice currency. The minimum Liddie publishes is in
     *     USD, so it is quoted only on USD invoices; other invoices get the message without a figure.
     */
    public static function forCreationFailure(PaymentCreationFailed $failure, ?string $invoiceCurrency = null): string
    {
        return match ($failure->reason) {
            PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::CONFIGURATION => self::t('This payment method is not available right now. Please choose another payment method.'),
            PaymentCreationFailed::ORDER_NOT_FOUND, PaymentCreationFailed::ORDER_NOT_PAYABLE => self::t('This order cannot be paid. Please contact the store.'),
            PaymentCreationFailed::UNSUPPORTED_CURRENCY => self::t('This payment method does not support the currency of this order.'),
            PaymentCreationFailed::INVALID_AMOUNT => self::t('This order total cannot be paid with this payment method.'),
            PaymentCreationFailed::BELOW_MINIMUM => self::belowMinimum($invoiceCurrency === null || strtoupper($invoiceCurrency) === 'USD' ? $failure->minimumUsd : null, $failure->minimumCertain),
            PaymentCreationFailed::ORDER_CHANGED => self::t('Your order changed after the payment started. Please contact the store.'),
            PaymentCreationFailed::TEMPORARY => self::t('The payment could not be started right now. Please try again in a few minutes.'),
            default => self::t('The payment could not be started. Please try again or choose another payment method.'),
        };
    }

    /**
     * @param bool $certain False when the core could only infer the minimum from a code-less
     *     refusal (PaymentCreationFailed::$minimumCertain): the payer is told it "may be" below.
     */
    public static function belowMinimum(?string $minimumUsd, bool $certain = true): string
    {
        $formatted = self::formatUsd($minimumUsd);
        if ($formatted === null) {
            return $certain
                ? self::t('This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.')
                : self::t('This amount may be below the minimum for the selected payment method. Choose another payment method or add items to your order.');
        }

        // The core's msgid carries %s; FOSSBilling translations use named placeholders, so it is substituted here.
        return str_replace('%s', $formatted, $certain
            ? self::t('This amount is below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.')
            : self::t('This amount may be below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.'));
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
            CustomerStatus::Paid => self::t('Thank you. Your payment was received and your order is confirmed.'),
            CustomerStatus::Processing => self::t('Your payment is being confirmed on the network. This page will update when it is complete.'),
            CustomerStatus::Underpaid => self::t('Your payment was received but it is less than the order total. The store will contact you.'),
            CustomerStatus::UnderReview => self::t('Your payment was received and is being reviewed by the store.'),
            CustomerStatus::Expired => self::t('The payment expired before it was completed. You can pay the order again.'),
            CustomerStatus::Cancelled => self::t('The payment was cancelled. You can pay the order again.'),
            CustomerStatus::Unknown => self::t('We could not find a payment for this order.'),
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

    /** Formats a USD amount for display; null when it is not a usable positive decimal. */
    public static function formatUsd(?string $amount): ?string
    {
        if ($amount === null || preg_match('/^\d{1,12}(\.\d{1,8})?$/D', $amount) !== 1) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        if (\strlen($fraction) < 2) {
            $fraction = str_pad($fraction, 2, '0');
        }

        return ltrim($whole, '0') === '' ? '0.' . $fraction : ltrim($whole, '0') . '.' . $fraction;
    }

    public static function t(string $msgid): string
    {
        if (!\function_exists('__trans')) {
            return $msgid;
        }
        $translated = __trans($msgid);

        return \is_string($translated) ? $translated : $msgid;
    }
}
