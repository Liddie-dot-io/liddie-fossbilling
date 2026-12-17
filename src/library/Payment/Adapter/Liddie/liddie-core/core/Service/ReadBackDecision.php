<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\Fulfillment;
use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Decisions from the payment detail alone (return URL and scheduled reconcile), and the
 * extra checks applied on top of the SDK's webhook decision.
 *
 * Without a webhook there is no signed `underpaid` verdict, so a settled payment is
 * fulfilled only when the exact amount received is at least the exact amount invoiced.
 * Anything short, missing or malformed is held (fail closed); a later verified webhook
 * with `underpaid: false` can still move a held order to paid, but only when the
 * read-back shortfall is rounding dust (at most ROUNDING_DUST_PERCENT of the invoice).
 */
final class ReadBackDecision
{
    private const OPEN_STATUSES = ['AWAITING_CURRENCY', 'WAITING', 'CONFIRMING', 'CONFIRMED', 'PARTIALLY_PAID', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING'];

    /**
     * The largest shortfall, in percent of the invoiced amount, that a signed `underpaid: false`
     * may cover. Liddie documents a tiny remainder from payer-wallet rounding on a fully paid
     * payment; anything larger contradicts the signed bit and is held like the read-back path.
     */
    private const ROUNDING_DUST_PERCENT = 1;

    /** @param array<string, mixed> $payment */
    public static function decide(array $payment): Decision
    {
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        if ($status === 'EXPIRED') {
            return new Decision(Outcome::Expired);
        }
        if ($status === 'CANCELLED' || $status === 'FAILED') {
            return new Decision(Outcome::Cancelled);
        }
        if (!\in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
            return new Decision(Outcome::Pending, \in_array($status, self::OPEN_STATUSES, true) ? '' : 'unknown payment status');
        }
        if (($payment['crossChainProcessed'] ?? null) === true) {
            return new Decision(Outcome::Review, 'a deposit in another currency was accepted for this payment');
        }
        $invoiced = Decimal::field($payment, 'amount');
        $received = Decimal::field($payment, 'amountPaid');
        if ($invoiced === null || $received === null || !Decimal::isPositive($invoiced)) {
            return new Decision(Outcome::Review, 'the settled payment does not report readable amounts');
        }
        if (Decimal::compare($received, $invoiced) < 0) {
            return new Decision(Outcome::Underpaid, sprintf('received %s of %s %s', $received, $invoiced, self::currency($payment)));
        }

        return self::screen($payment, new Decision(Outcome::Fulfil));
    }

    /**
     * The webhook path: the SDK's decision over the signed payload and the read-back,
     * then the same AML screen.
     *
     * @param array<string, mixed> $webhookPayload
     * @param array<string, mixed> $payment
     */
    public static function decideWithWebhook(array $webhookPayload, array $payment): Decision
    {
        $outcome = Outcome::fromFulfillment(Fulfillment::decide($webhookPayload, $payment));

        if ($outcome === Outcome::Fulfil && !self::coversInvoice($payment)) {
            // The signed bit is one source; the read-back amounts are another, and they disagree.
            $outcome = Outcome::Underpaid;
        }

        return match ($outcome) {
            Outcome::Fulfil => self::screen($payment, new Decision(Outcome::Fulfil)),
            Outcome::Underpaid => new Decision(Outcome::Underpaid, sprintf(
                'received %s of %s %s',
                Decimal::field($payment, 'amountPaid') ?? 'an unknown amount',
                Decimal::field($payment, 'amount') ?? 'an unknown amount',
                self::currency($payment),
            )),
            Outcome::Review => new Decision(Outcome::Review, 'the delivery and the payment read back from Liddie disagree, or the deposit was outside the normal flow'),
            default => new Decision($outcome),
        };
    }

    /**
     * Whether the read-back received amount covers the invoiced amount, allowing only
     * rounding dust (ROUNDING_DUST_PERCENT). Missing or malformed amounts do not cover it.
     *
     * @param array<string, mixed> $payment
     */
    private static function coversInvoice(array $payment): bool
    {
        $invoiced = Decimal::field($payment, 'amount');
        $received = Decimal::field($payment, 'amountPaid');
        if ($invoiced === null || $received === null || !Decimal::isPositive($invoiced)) {
            return false;
        }

        return Decimal::compare(
            Decimal::multiplyBy($received, 100),
            Decimal::multiplyBy($invoiced, 100 - self::ROUNDING_DUST_PERCENT),
        ) >= 0;
    }

    /**
     * An AML flag never blocks the money (it is already credited to the merchant) but
     * an order flagged by screening is not shipped automatically.
     *
     * @param array<string, mixed> $payment
     */
    private static function screen(array $payment, Decision $decision): Decision
    {
        $aml = $payment['aml'] ?? null;
        if (\is_array($aml) && ($aml['status'] ?? null) === 'flagged') {
            return new Decision(Outcome::Review, 'the payment was flagged by AML screening');
        }

        return $decision;
    }

    /** @param array<string, mixed> $payment */
    private static function currency(array $payment): string
    {
        $currency = $payment['currency'] ?? null;

        return \is_string($currency) && preg_match('/^[A-Z0-9_]{2,20}$/D', $currency) === 1 ? $currency : '';
    }
}
