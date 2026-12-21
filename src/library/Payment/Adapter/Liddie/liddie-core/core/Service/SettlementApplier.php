<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\ClosesUnpaidOrders;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\ProcessedEvents;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\SystemClock;

/**
 * Applies a decision to an order, exactly once. Shared by the webhook, the return URL
 * and the reconcile, so all three behave identically.
 *
 * - Fulfil: OrderStore::markPaid() (compare-and-set). Only the call that made the change
 *   reports markedPaid; a concurrent or replayed delivery is a no-op.
 * - Underpaid / Review: OrderStore::holdForReview() and a merchant note. Never paid.
 * - Expired / Cancelled after money was received (ReadBackDecision::endedWithMoney(): the
 *   read-back, the signed delivery or any earlier read showed a positive amount): Underpaid,
 *   or Review when the ended payment claims the whole amount. Never a clean end, so the
 *   payer is never offered a new payment for the full total.
 * - Expired / Cancelled with nothing ever received: a note. When the store implements ClosesUnpaidOrders and the
 *   read-back shows the order's latest payment ended with exactly nothing received, the
 *   order is also closed (a late deposit can still settle that payment); the note then
 *   says the order is closed instead of offering a new payment.
 * - Every applied read-back of the order's latest payment is also recorded as its last
 *   confirmed state (PaymentSnapshots), for display only, after the money path ran.
 * - A settled payment the order cannot take (already paid by another payment, or no
 *   longer awaiting payment) is never dropped silently: it gets a note and an error log.
 */
final class SettlementApplier
{
    private readonly PaymentSnapshots $snapshots;

    public function __construct(
        private readonly OrderStore $orders,
        private readonly ProcessedEvents $events,
        private readonly Logger $logger,
        ?PaymentSnapshots $snapshots = null,
    ) {
        $this->snapshots = $snapshots ?? new PaymentSnapshots($orders, $logger, new SystemClock());
    }

    /** The last-confirmed-state recorder this applier writes to. */
    public function snapshots(): PaymentSnapshots
    {
        return $this->snapshots;
    }

    /**
     * @param array<string, mixed> $payment The read-back.
     * @param array<string, mixed> $signedPayload The verified webhook body, [] off the webhook path.
     */
    public function apply(Order $order, string $paymentId, Decision $decision, array $payment, array $signedPayload = []): ApplyResult
    {
        $receivedBefore = $this->rememberReceipt($order->id, $paymentId, $payment, $signedPayload);
        if ($decision->outcome === Outcome::Expired || $decision->outcome === Outcome::Cancelled) {
            // An ended payment that received money is never a clean end: no full-total pay-again.
            $decision = ReadBackDecision::endedWithMoney($payment, $receivedBefore, $signedPayload) ?? $decision;
        }
        $result = match ($decision->outcome) {
            Outcome::Fulfil => $this->fulfil($order, $paymentId, $decision, $payment),
            Outcome::Underpaid => $this->hold($order, $paymentId, $decision, $this->underpaidNote($paymentId, $payment)),
            Outcome::Review => $this->hold($order, $paymentId, $decision, sprintf(
                Terms::NOTE_REVIEW,
                $paymentId,
                $decision->reason,
            )),
            Outcome::Expired, Outcome::Cancelled => $this->noteOnly($order, $paymentId, $decision, $payment, $receivedBefore),
            Outcome::Pending => $this->pending($order, $paymentId, $decision, $payment),
        };
        $paymentStatus = $payment['status'] ?? null;
        $this->snapshots->record($order, $paymentId, CustomerStatus::fromOutcome($decision->outcome, \is_string($paymentStatus) ? $paymentStatus : null), $payment);

        return $result->withPaymentStatus($paymentStatus);
    }

    /**
     * Whether any read of this payment ever showed money received. A positive amount on the
     * read-back or the signed delivery is remembered durably (ProcessedEvents), so a later
     * read that lost it (stale "0", missing field) cannot turn the payment into a clean end.
     * Returns what was known BEFORE this call, the current read included.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $signedPayload
     */
    private function rememberReceipt(string $orderId, string $paymentId, array $payment, array $signedPayload): bool
    {
        $key = self::eventKey($orderId, sprintf('received:%s', $paymentId));
        $seen = $this->events->has($key);
        if (ReadBackDecision::largestReceived($payment) !== null || ReadBackDecision::largestReceived($signedPayload) !== null) {
            if (!$seen) {
                $this->events->remember($key);
            }

            return true;
        }

        return $seen;
    }

    /**
     * Whether any read of any payment attached to the order ever showed money received (the
     * durable markers). A store must never offer a new payment for the full total, nor close
     * the order, while this is true.
     */
    public function receivedForOrder(Order $order): bool
    {
        foreach ($order->paymentIds as $paymentId) {
            if ($this->events->has(self::eventKey($order->id, sprintf('received:%s', $paymentId)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Underpaid note in the panel words: settled short (NOTE_UNDERPAID), or ended after a
     * partial deposit (NOTE_UNDERPAID_ENDED). A zero or missing Received on an ended payment
     * reads Terms::FIGURE_NOT_CONFIRMED: the hold came from an earlier read that showed money.
     *
     * @param array<string, mixed> $payment
     */
    private function underpaidNote(string $paymentId, array $payment): string
    {
        $status = $payment['status'] ?? null;
        $ended = \in_array($status, ReadBackDecision::ENDED_STATUSES, true);
        $currency = self::currency($payment);
        $requested = Decimal::field($payment, 'amount');
        $received = Decimal::field($payment, 'amountPaid');
        if ($ended && $received !== null && !Decimal::isPositive($received)) {
            $received = null;
        }
        $remaining = $received !== null && $requested !== null ? self::sameScale(Decimal::subtract($requested, $received), $requested, $received) : null;
        $figures = [self::figure($requested, $currency), self::figure($received, $currency), self::figure($remaining, $currency)];
        if (!$ended) {
            return sprintf(Terms::NOTE_UNDERPAID, $paymentId, ...$figures);
        }

        return sprintf(
            Terms::NOTE_UNDERPAID_ENDED,
            $paymentId,
            ...[...$figures, $status === 'EXPIRED' ? Terms::STATUS_EXPIRED : Terms::STATUS_CANCELLED],
        );
    }

    /** @param array<string, mixed> $payment */
    private function fulfil(Order $order, string $paymentId, Decision $decision, array $payment): ApplyResult
    {
        // A fulfil always reports a received amount (ReadBackDecision); a caller-made decision
        // without one still never prints "?" nor a coin after "not confirmed".
        $amount = Decimal::field($payment, 'amountPaid');
        $received = $amount ?? Terms::FIGURE_NOT_CONFIRMED;
        $currency = $amount === null ? '' : self::currency($payment);
        $paidNote = self::paidNote(Terms::NOTE_PAID, $paymentId, $received, $currency);
        if ($this->orders->markPaid($order->id, $paymentId)) {
            $this->logger->log('info', 'Order marked as paid', ['orderId' => $order->id, 'paymentId' => $paymentId]);
            $this->noteOnce($order->id, sprintf('paid:%s', $paymentId), $paidNote);

            return new ApplyResult($decision, true, false);
        }

        // The compare-and-set did not change anything: find out why from the stored state.
        $current = $this->orders->find($order->id);
        if ($current !== null && $current->state === OrderState::Paid && $current->paidByPaymentId === $paymentId) {
            // A duplicate or concurrent delivery. The note is written here too (once), so a
            // note that failed after the transition is completed by the retry.
            $this->noteOnce($order->id, sprintf('paid:%s', $paymentId), $paidNote);

            return new ApplyResult($decision, false, false);
        }
        if ($current !== null && $current->state === OrderState::Paid) {
            $this->logger->log('warning', 'A second payment settled for an order that is already paid', ['orderId' => $order->id, 'paymentId' => $paymentId]);
            $this->noteOnce($order->id, sprintf('extra:%s', $paymentId), self::paidNote(Terms::NOTE_PAID_AGAIN, $paymentId, $received, $currency));

            return new ApplyResult($decision, false, false);
        }

        $this->logger->log('error', 'A payment settled in full for an order that is no longer awaiting payment', ['orderId' => $order->id, 'paymentId' => $paymentId]);
        // The durable review flag, not only a note: real money arrived for a closed order.
        $this->orders->holdForReview($order->id);
        $this->noteOnce($order->id, sprintf('orphan:%s', $paymentId), self::paidNote(Terms::NOTE_PAID_CLOSED_ORDER, $paymentId, $received, $currency));

        return new ApplyResult($decision, false, false);
    }

    private function hold(Order $order, string $paymentId, Decision $decision, string $note): ApplyResult
    {
        $held = $this->orders->holdForReview($order->id);
        $this->logger->log('warning', 'Payment needs review; order not fulfilled', ['orderId' => $order->id, 'paymentId' => $paymentId, 'outcome' => $decision->outcome->value]);
        $this->noteOnce($order->id, sprintf('%s:%s:%s', $decision->outcome->value, $paymentId, substr(hash('sha256', $decision->reason), 0, 16)), $note);

        return new ApplyResult($decision, false, $held);
    }

    /**
     * A clean end (nothing ever received): close the order when the store can and the
     * read-back proves it, then write the note that matches what the payer can do now (a new
     * payment for this order, or a new order when it is closed).
     *
     * @param array<string, mixed> $payment
     */
    private function noteOnly(Order $order, string $paymentId, Decision $decision, array $payment, bool $receivedBefore): ApplyResult
    {
        $expired = $decision->outcome === Outcome::Expired;
        $closed = false;
        if ($this->orders instanceof ClosesUnpaidOrders) {
            if (!$receivedBefore && self::endedUnpaid($order, $paymentId, $payment) && !$this->receivedForOrder($order)) {
                $closed = $this->orders->closeUnpaid($order->id, $paymentId, $expired);
                if ($closed) {
                    $this->logger->log('info', 'Closed an order whose payment ended unpaid', ['orderId' => $order->id, 'paymentId' => $paymentId, 'outcome' => $decision->outcome->value]);
                }
            }
            // A retry after a failed note finds the order already closed (by this core or by hand).
            $closed = $closed || $order->state === OrderState::Other;
        }
        $note = match (true) {
            $expired && $closed => Terms::NOTE_EXPIRED_ORDER_CLOSED,
            $expired => Terms::NOTE_EXPIRED,
            $closed => Terms::NOTE_CANCELLED_ORDER_CLOSED,
            default => Terms::NOTE_CANCELLED,
        };
        $this->noteOnce($order->id, sprintf('%s:%s', $decision->outcome->value, $paymentId), sprintf($note, $paymentId));

        return new ApplyResult($decision, false, false);
    }

    /**
     * Whether the read-back itself (not a webhook payload) shows that the order's latest
     * payment ended with exactly nothing received. A missing, odd or positive amount keeps
     * the order open: closing is only a convenience, never worth a wrong guess.
     *
     * @param array<string, mixed> $payment
     */
    private static function endedUnpaid(Order $order, string $paymentId, array $payment): bool
    {
        if ($order->state !== OrderState::Pending || $order->latestPaymentId() !== $paymentId || ($payment['_id'] ?? null) !== $paymentId) {
            return false;
        }
        if (!\in_array($payment['status'] ?? null, ['EXPIRED', 'CANCELLED', 'FAILED'], true)) {
            return false;
        }
        $received = Decimal::field($payment, 'amountPaid');

        return $received !== null && Decimal::compare($received, '0') === 0;
    }

    /** @param array<string, mixed> $payment */
    private function pending(Order $order, string $paymentId, Decision $decision, array $payment): ApplyResult
    {
        if (($payment['status'] ?? null) === 'PARTIALLY_PAID') {
            $received = Decimal::field($payment, 'amountPaid');
            $requested = Decimal::field($payment, 'amount');
            // Remaining only when both figures are usable and received does not exceed the
            // request: an inflated or missing read-back never prints a made-up remainder.
            $remaining = $received !== null && $requested !== null ? self::sameScale(Decimal::subtract($requested, $received), $requested, $received) : null;
            $currency = self::currency($payment);
            $this->noteOnce($order->id, sprintf('partial:%s:%s', $paymentId, $received ?? '?'), sprintf(
                Terms::NOTE_PARTIALLY_PAID,
                $paymentId,
                self::figure($requested, $currency),
                self::figure($received, $currency),
                self::figure($remaining, $currency),
            ));
        }

        return new ApplyResult($decision, false, false);
    }

    /**
     * The read-back ticker for a merchant note. Anything that is not an upper-case ticker
     * (absent, odd type, markup) is left out: the read-back is untrusted and notes are
     * rendered by platform admin screens.
     *
     * @param array<string, mixed> $payment
     */
    private static function currency(array $payment): string
    {
        $currency = $payment['currency'] ?? null;

        return \is_string($currency) && preg_match('/^[A-Z0-9_]{2,20}$/D', $currency) === 1 ? $currency : '';
    }

    /**
     * Remaining written with as many decimals as the longer of Requested and Received, so the
     * three figures of the note line up ("0.22397510", never "0.2239751" under "0.22397509").
     */
    private static function sameScale(?string $amount, string ...$others): ?string
    {
        if ($amount === null) {
            return null;
        }
        $scale = 0;
        foreach ($others as $other) {
            $scale = max($scale, \strlen(explode('.', $other, 2)[1] ?? ''));
        }
        [$integer, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return $scale === 0 ? $integer : $integer . '.' . str_pad($fraction, $scale, '0');
    }

    /** A paid note ("%2$s %3$s"): without a coin the gap it leaves is closed ("(not confirmed received)"). */
    private static function paidNote(string $template, string $paymentId, string $received, string $currency): string
    {
        $note = sprintf($template, $paymentId, $received, $currency);

        return $currency === '' ? str_replace(['  ', ' )'], [' ', ')'], $note) : $note;
    }

    /** "0.25 LTC"; the bare amount without a valid coin; Terms::FIGURE_NOT_CONFIRMED without a usable amount. */
    private static function figure(?string $amount, string $currency): string
    {
        if ($amount === null) {
            return Terms::FIGURE_NOT_CONFIRMED;
        }

        return $currency === '' ? $amount : $amount . ' ' . $currency;
    }

    /** A merchant note written once per key, for callers that are not applying a decision. */
    public function noteOnceFor(string $orderId, string $key, string $note): void
    {
        $this->noteOnce($orderId, $key, $note);
    }

    /** The ProcessedEvents key of an order-scoped event (at most 200 characters). */
    private static function eventKey(string $orderId, string $key): string
    {
        $key = 'liddie:' . $orderId . ':' . $key;

        return \strlen($key) > 200 ? 'liddie:' . hash('sha256', $key) : $key;
    }

    private function noteOnce(string $orderId, string $key, string $note): void
    {
        $key = self::eventKey($orderId, $key);
        if (!$this->events->remember($key)) {
            return;
        }
        try {
            $this->orders->addNote($orderId, $note);
        } catch (\Throwable $e) {
            $this->events->forget($key);
            throw $e;
        }
    }
}
