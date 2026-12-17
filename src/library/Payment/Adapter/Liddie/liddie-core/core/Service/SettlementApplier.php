<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\ProcessedEvents;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Applies a decision to an order, exactly once. Shared by the webhook, the return URL
 * and the reconcile, so all three behave identically.
 *
 * - Fulfil: OrderStore::markPaid() (compare-and-set). Only the call that made the change
 *   reports markedPaid; a concurrent or replayed delivery is a no-op.
 * - Underpaid / Review: OrderStore::holdForReview() and a merchant note. Never paid.
 * - Expired / Cancelled: a note only; the order stays payable (a late deposit can still
 *   settle an expired payment).
 * - A settled payment the order cannot take (already paid by another payment, or no
 *   longer awaiting payment) is never dropped silently: it gets a note and an error log.
 */
final class SettlementApplier
{
    public function __construct(
        private readonly OrderStore $orders,
        private readonly ProcessedEvents $events,
        private readonly Logger $logger,
    ) {
    }

    /** @param array<string, mixed> $payment */
    public function apply(Order $order, string $paymentId, Decision $decision, array $payment): ApplyResult
    {
        return match ($decision->outcome) {
            Outcome::Fulfil => $this->fulfil($order, $paymentId, $decision, $payment),
            Outcome::Underpaid => $this->hold($order, $paymentId, $decision, sprintf(
                'Liddie payment %s settled underpaid (%s). The order was not fulfilled: review it, then refund the payer or ask for the difference.',
                $paymentId,
                $decision->reason,
            )),
            Outcome::Review => $this->hold($order, $paymentId, $decision, sprintf(
                'Liddie payment %s needs review: %s. The order was not fulfilled automatically.',
                $paymentId,
                $decision->reason,
            )),
            Outcome::Expired => $this->noteOnly($order, $paymentId, $decision, sprintf(
                'Liddie payment %s expired before it was fully paid. A late deposit can still settle it; the payer may also pay again.',
                $paymentId,
            )),
            Outcome::Cancelled => $this->noteOnly($order, $paymentId, $decision, sprintf(
                'Liddie payment %s was cancelled before it was paid.',
                $paymentId,
            )),
            Outcome::Pending => $this->pending($order, $paymentId, $decision, $payment),
        };
    }

    /** @param array<string, mixed> $payment */
    private function fulfil(Order $order, string $paymentId, Decision $decision, array $payment): ApplyResult
    {
        $received = Decimal::field($payment, 'amountPaid') ?? '?';
        $currency = self::currency($payment);
        $paidNote = sprintf(
            'Liddie payment %s settled in full (%s %s received). The order is marked as paid.',
            $paymentId,
            $received,
            $currency,
        );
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
            $this->noteOnce($order->id, sprintf('extra:%s', $paymentId), sprintf(
                'Liddie payment %s also settled in full (%s %s) for this order, which another payment already paid. Review it and refund the payer if it is a duplicate.',
                $paymentId,
                $received,
                $currency,
            ));

            return new ApplyResult($decision, false, false);
        }

        $this->logger->log('error', 'A payment settled in full for an order that is no longer awaiting payment', ['orderId' => $order->id, 'paymentId' => $paymentId]);
        // The durable review flag, not only a note: real money arrived for a closed order.
        $this->orders->holdForReview($order->id);
        $this->noteOnce($order->id, sprintf('orphan:%s', $paymentId), sprintf(
            'Liddie payment %s settled in full (%s %s), but the order is no longer awaiting payment, so it was not marked as paid. Review it: ship the order or refund the payer.',
            $paymentId,
            $received,
            $currency,
        ));

        return new ApplyResult($decision, false, false);
    }

    private function hold(Order $order, string $paymentId, Decision $decision, string $note): ApplyResult
    {
        $held = $this->orders->holdForReview($order->id);
        $this->logger->log('warning', 'Payment needs review; order not fulfilled', ['orderId' => $order->id, 'paymentId' => $paymentId, 'outcome' => $decision->outcome->value]);
        $this->noteOnce($order->id, sprintf('%s:%s:%s', $decision->outcome->value, $paymentId, substr(hash('sha256', $decision->reason), 0, 16)), $note);

        return new ApplyResult($decision, false, $held);
    }

    private function noteOnly(Order $order, string $paymentId, Decision $decision, string $note): ApplyResult
    {
        $this->noteOnce($order->id, sprintf('%s:%s', $decision->outcome->value, $paymentId), $note);

        return new ApplyResult($decision, false, false);
    }

    /** @param array<string, mixed> $payment */
    private function pending(Order $order, string $paymentId, Decision $decision, array $payment): ApplyResult
    {
        if (($payment['status'] ?? null) === 'PARTIALLY_PAID') {
            $received = Decimal::field($payment, 'amountPaid') ?? '?';
            $invoiced = Decimal::field($payment, 'amount') ?? '?';
            $currency = self::currency($payment);
            $this->noteOnce($order->id, sprintf('partial:%s:%s', $paymentId, $received), sprintf(
                'Liddie payment %s is partially paid: %s of %s %s received so far. Waiting for the rest.',
                $paymentId,
                $received,
                $invoiced,
                $currency,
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

    /** A merchant note written once per key, for callers that are not applying a decision. */
    public function noteOnceFor(string $orderId, string $key, string $note): void
    {
        $this->noteOnce($orderId, $key, $note);
    }

    private function noteOnce(string $orderId, string $key, string $note): void
    {
        $key = 'liddie:' . $orderId . ':' . $key;
        if (\strlen($key) > 200) {
            $key = 'liddie:' . hash('sha256', $key);
        }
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
