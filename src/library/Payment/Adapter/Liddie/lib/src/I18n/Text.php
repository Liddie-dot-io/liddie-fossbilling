<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\I18n;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\PayerContext;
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
 * cannot drift to its own wording. Every payer sentence is the invoice variant the core
 * picks (PayerContext::Invoice: "invoice", "support", never "order" or "the store"). Texts the
 * table has no concept for (the coin switch, a replaced payment) are written here with the
 * same words. Plain ASCII, no glyphs.
 */
final class Text
{
    /** Every sentence below names what the payer pays as an invoice (core PayerContext::Invoice). */
    private const CONTEXT = PayerContext::Invoice;

    /**
     * The refusal of a payment, in the invoice context (core CustomerMessages::forRefusal()).
     *
     * @param string|null $coin The coin the payment was requested in; null when the payer picks
     *     the coin on the Liddie checkout page (a below-minimum refusal then says "to pay with crypto").
     * @param string|null $minimumAmount For BELOW_MINIMUM: the minimum to quote, in $minimumCurrency.
     * @param string|null $minimumCurrency For BELOW_MINIMUM: always the invoice currency (never another one).
     */
    public static function forCreationFailure(PaymentCreationFailed $failure, ?string $coin = null, ?string $minimumAmount = null, ?string $minimumCurrency = null): string
    {
        if ($failure->reason === PaymentCreationFailed::BELOW_MINIMUM) {
            return self::belowMinimum($minimumAmount, $minimumCurrency, $failure->minimumCertain, $coin);
        }

        return self::message(CustomerMessages::forRefusal($failure, self::CONTEXT, $coin));
    }

    /**
     * The total is below the minimum (core CustomerMessages::belowMinimum(), invoice context):
     * "for the selected payment method" when the payer chose a coin, "to pay with crypto" when
     * no coin is chosen (the payer picks it on Liddie, or every offered coin is below).
     *
     * @param string|null $amount The minimum, in $currency (the invoice currency), or null when no figure is known.
     * @param bool $certain False when the core could only infer the minimum from a code-less refusal (never quotes a figure).
     * @param string|null $coin The coin chosen, or null when none is.
     */
    public static function belowMinimum(?string $amount, ?string $currency, bool $certain = true, ?string $coin = null): string
    {
        $figure = $certain && $amount !== null && $currency !== null && preg_match('/^[A-Z]{3}$/D', $currency) === 1
            ? Terms::minimumAmount($amount, $currency)
            : null;
        $sentence = self::message(CustomerMessages::belowMinimum($coin, $certain, $figure !== null, self::CONTEXT));

        return $figure === null ? $sentence : sprintf($sentence, $figure, $currency);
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

    /**
     * The invoice currency cannot be paid with Liddie (not USD or EUR, or not the account's
     * display currency). Names the currency (core CustomerMessages::unsupportedCurrencyIn(),
     * invoice context) when it is a three-letter code; anything else gets the core sentence
     * without a code, so an odd stored value is never printed.
     */
    public static function unsupportedCurrency(?string $currency = null): string
    {
        $code = $currency === null ? '' : strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/D', $code) === 1) {
            return sprintf(self::t('This payment method is not available for invoices in %s. Please choose another payment method.'), $code);
        }

        return self::message(CustomerMessages::forRefusal(new PaymentCreationFailed(PaymentCreationFailed::UNSUPPORTED_CURRENCY, 'unsupported currency'), self::CONTEXT, null));
    }

    /**
     * An open payment already received part of the amount: the core's partially-paid message
     * for a page that offers the Liddie checkout (shown above Continue to payment). The figures
     * are shown under it as a list (partialFigures()), like the other Liddie plugins.
     */
    public static function partiallyPaid(): string
    {
        return self::forStatus(CustomerStatus::PartiallyPaid, true);
    }

    /**
     * What was received and what is still due, as label/value rows ("Received" / "Remaining",
     * core Terms::RECEIVED and Terms::REMAINING), each figure with the coin symbol.
     *
     * @param string $received Plain decimal received so far.
     * @param string|null $due Plain decimal still due, when it is known (no row otherwise).
     * @return list<array{0: string, 1: string}>
     */
    public static function partialFigures(string $received, ?string $due, string $coin): array
    {
        $symbol = CoinCatalogue::symbol($coin);
        $rows = [[self::received(), $received . ' ' . $symbol]];
        if ($due !== null) {
            $rows[] = [self::remaining(), $due . ' ' . $symbol];
        }

        return $rows;
    }

    /** Core Terms::RECEIVED. */
    public static function received(): string
    {
        return self::t('Received');
    }

    /** Core Terms::REMAINING. */
    public static function remaining(): string
    {
        return self::t('Remaining');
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

    /**
     * The payment-state sentence (core CustomerMessages::forStatus(), invoice context).
     *
     * @param bool $onPaymentPage True when the view that shows it offers the Liddie checkout
     *     (Continue to payment, or the coin picker): the open states then never say "return to
     *     the payment page", which is where the payer already is.
     * @param bool $paymentOffered False when the view offers no payment step at all (after a
     *     failed read): the core's _CHECK_AGAIN sentences, which promise none.
     */
    public static function forStatus(CustomerStatus $status, bool $onPaymentPage, bool $paymentOffered = true): string
    {
        return self::message(CustomerMessages::forStatus($status, self::CONTEXT, $onPaymentPage, false, $paymentOffered));
    }

    /**
     * Shown with the stored status when Liddie could not be read just now (core
     * CustomerMessages::STATUS_LAST_CONFIRMED): the status and figures are the last confirmed ones.
     */
    public static function lastConfirmed(): string
    {
        return self::t('We could not check your payment just now. This is its last confirmed status.');
    }

    /** Shown on the payment page while the gateway runs in the sandbox (core Terms::TEST_MODE_NOTICE). */
    public static function testMode(): string
    {
        return self::t('Test mode: no real money is moved.');
    }

    /**
     * The payer sentence the core picked, through a literal msgid (FOSSBilling's extractor needs
     * literals). Every sentence the core can return in the invoice context is listed;
     * TermsAdoptionTest asserts it, so the default is never reached.
     */
    private static function message(string $source): string
    {
        return match ($source) {
            // Refusals.
            'This payment method is not available right now. Please choose another payment method.' => self::t('This payment method is not available right now. Please choose another payment method.'),
            'This invoice cannot be paid. Please contact support.' => self::t('This invoice cannot be paid. Please contact support.'),
            'This payment method does not support the currency of this invoice. Please choose another payment method.' => self::t('This payment method does not support the currency of this invoice. Please choose another payment method.'),
            'This invoice total cannot be paid with this payment method. Please choose another payment method.' => self::t('This invoice total cannot be paid with this payment method. Please choose another payment method.'),
            'This invoice changed after the payment started. Please contact support.' => self::t('This invoice changed after the payment started. Please contact support.'),
            'The payment could not be started right now. Please try again in a few minutes.' => self::t('The payment could not be started right now. Please try again in a few minutes.'),
            'The payment could not be started. Please try again or choose another payment method.' => self::t('The payment could not be started. Please try again or choose another payment method.'),
            // Below the minimum: a coin chosen, or none (the payer picks on Liddie).
            'This amount is below the minimum for the selected payment method. Please choose another payment method.' => self::t('This amount is below the minimum for the selected payment method. Please choose another payment method.'),
            'This amount is below the minimum to pay with crypto. Please choose another payment method.' => self::t('This amount is below the minimum to pay with crypto. Please choose another payment method.'),
            'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Please choose another payment method.' => self::t('This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Please choose another payment method.'),
            'This amount is below the minimum to pay with crypto (minimum %1$s %2$s). Please choose another payment method.' => self::t('This amount is below the minimum to pay with crypto (minimum %1$s %2$s). Please choose another payment method.'),
            'This amount may be below the minimum for the selected payment method. Please choose another payment method.' => self::t('This amount may be below the minimum for the selected payment method. Please choose another payment method.'),
            'This amount may be below the minimum to pay with crypto. Please choose another payment method.' => self::t('This amount may be below the minimum to pay with crypto. Please choose another payment method.'),
            // Payment states.
            'Thank you. Your payment was received and your invoice is paid.' => self::t('Thank you. Your payment was received and your invoice is paid.'),
            'Your payment is being confirmed on the network. This page will update when it is complete.' => self::t('Your payment is being confirmed on the network. This page will update when it is complete.'),
            'We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.' => self::t('We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.'),
            'We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise complete it on the Liddie checkout page.' => self::t('We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise complete it on the Liddie checkout page.'),
            'Part of your payment was received, but the invoice total is not covered yet. Return to the payment page to send the remaining amount.' => self::t('Part of your payment was received, but the invoice total is not covered yet. Return to the payment page to send the remaining amount.'),
            'Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.' => self::t('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.'),
            'Your payment was received but it is less than the invoice total. Support will contact you.' => self::t('Your payment was received but it is less than the invoice total. Support will contact you.'),
            'Your payment was received and is being reviewed by support.' => self::t('Your payment was received and is being reviewed by support.'),
            'The payment expired before it was completed. You can pay the invoice again.' => self::t('The payment expired before it was completed. You can pay the invoice again.'),
            'The payment was cancelled. You can pay the invoice again.' => self::t('The payment was cancelled. You can pay the invoice again.'),
            'We could not find a payment for this invoice.' => self::t('We could not find a payment for this invoice.'),
            // No payment step on the page (a failed read): the sentence promises none.
            'We have not received your payment yet. If you already sent it, please check again in a moment.' => self::t('We have not received your payment yet. If you already sent it, please check again in a moment.'),
            'Part of your payment was received, but the invoice total is not covered yet. Please check again in a moment before you send the remaining amount.' => self::t('Part of your payment was received, but the invoice total is not covered yet. Please check again in a moment before you send the remaining amount.'),
            'The payment expired before it was completed. Please check again in a moment.' => self::t('The payment expired before it was completed. Please check again in a moment.'),
            'The payment was cancelled. Please check again in a moment.' => self::t('The payment was cancelled. Please check again in a moment.'),
            default => self::t($source),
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
