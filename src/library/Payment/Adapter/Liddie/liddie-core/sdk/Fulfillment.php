<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie;

/**
 * Decide what to do with an order after a verified webhook.
 */
final class Fulfillment
{
    /** Settled and fully paid: ship the order. */
    public const FULFIL = 'fulfil';
    /** Settled, but short: money received, order NOT fulfilled. */
    public const UNDERPAID = 'underpaid';
    /**
     * Money received outside the normal flow: a repeat deposit to an already settled
     * address (a child payment) or an accepted wrong-currency deposit, or a webhook that
     * does not describe the payment passed in, or a payment.finished that reports another
     * amount than the API. Credit the customer and review by hand;
     * never ship automatically.
     */
    public const REVIEW = 'review';
    /** Expired before it was fully paid. NOT final: a late deposit to the same address can still settle it. */
    public const EXPIRED = 'expired';
    /** Cancelled before anything was paid. */
    public const CANCELLED = 'cancelled';
    /** Nothing to do yet; a later delivery carries the final state. */
    public const PENDING = 'pending';

    /** The event Liddie sends once a payment is settled to you. */
    public const FINAL_EVENT = 'payment.finished';

    /**
     * Combine the verified webhook with the payment read back from the API.
     *
     * @param array<string, mixed> $webhookPayload Verified webhook body (carries the `underpaid` flag).
     * @param array<string, mixed> $payment Fresh result of LiddieClient::getPayment().
     * @return self::FULFIL|self::UNDERPAID|self::REVIEW|self::EXPIRED|self::CANCELLED|self::PENDING
     */
    public static function decide(array $webhookPayload, array $payment): string
    {
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        if ($status === 'EXPIRED') {
            return self::EXPIRED;
        }
        if ($status === 'CANCELLED' || $status === 'FAILED') {
            return self::CANCELLED;
        }
        if (!\in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
            return self::PENDING;
        }

        // The webhook must describe the payment that was read back.
        $webhookPaymentId = $webhookPayload['paymentId'] ?? null;
        if (!\is_string($webhookPaymentId) || $webhookPaymentId !== ($payment['_id'] ?? null)) {
            return self::REVIEW;
        }

        // A repeat deposit (child payment) or an accepted wrong-currency deposit is money
        // received, but its amount was set to whatever arrived, so `underpaid` is always
        // false on it and says nothing about the original order.
        if (self::isOutOfBand($webhookPayload) || self::isOutOfBand($payment)) {
            return self::REVIEW;
        }

        // The `underpaid` verdict lives on the signed webhook, not on the payment detail.
        // It only describes the payment if both report the same amount received. An older
        // delivery processed late describes an earlier state, so wait for the final one; but
        // the final delivery itself is sent once, so a mismatch there needs a person.
        if (!self::sameAmount($webhookPayload['amountPaid'] ?? null, $payment['amountPaid'] ?? null)) {
            return ($webhookPayload['event'] ?? null) === self::FINAL_EVENT ? self::REVIEW : self::PENDING;
        }

        // A settled payment can still be short. Anything but an explicit false means "do not ship".
        if (($webhookPayload['underpaid'] ?? null) !== false) {
            return self::UNDERPAID;
        }

        return self::FULFIL;
    }

    /** @param array<string, mixed> $body */
    private static function isOutOfBand(array $body): bool
    {
        return ($body['repeatDeposit'] ?? null) === true
            || ($body['parentPaymentId'] ?? null) !== null
            || ($body['crossChainProcessed'] ?? null) === true;
    }

    /** json_decode turns 100 into int and 100.5 into float; compare numerically, never across types. */
    private static function sameAmount(mixed $a, mixed $b): bool
    {
        if (!(\is_int($a) || \is_float($a)) || !(\is_int($b) || \is_float($b))) {
            return false;
        }
        if (!is_finite((float) $a) || !is_finite((float) $b)) {
            return false;
        }

        return (float) $a === (float) $b;
    }
}
