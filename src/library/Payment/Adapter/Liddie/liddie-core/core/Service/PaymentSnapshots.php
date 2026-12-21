<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\StoresPaymentSnapshots;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Records and reads the last confirmed state of an order's latest payment
 * (Domain\PaymentSnapshot) through the optional Port\StoresPaymentSnapshots of the order
 * store. Display only: nothing that decides money reads it.
 *
 * Zero-trust both ways:
 * - Recording never throws into a settlement (a failed write is logged; the money path
 *   already ran). Only the order's LATEST payment is recorded, so an older attempt read
 *   later never replaces what the newest one showed.
 * - A later read can be stale. For the same payment, a status that involved money (Paid,
 *   Underpaid, Under review) is never replaced by an open or clean-end status, Received never
 *   goes down (the larger confirmed figure stays), and a figure a read lacks keeps the
 *   previous one. A read never invents a figure: an unknown figure stays unknown. A Received
 *   of zero kept from an earlier read (WAITING) never becomes the figure of a status that
 *   means money arrived: it stays unknown (PaymentSnapshot drops it), so a stale zero after a
 *   webhook that reported money never prints "Received 0".
 * - Reading returns null for a store without the capability, a throwing store, a malformed
 *   text, or a snapshot of a payment that is not the order's latest.
 */
final class PaymentSnapshots
{
    private const MONEY_STATUSES = [CustomerStatus::Paid, CustomerStatus::Underpaid, CustomerStatus::UnderReview];

    public function __construct(
        private readonly OrderStore $orders,
        private readonly Logger $logger,
        private readonly Clock $clock,
    ) {
    }

    /** Whether the order store keeps snapshots at all. */
    public function supported(): bool
    {
        return $this->orders instanceof StoresPaymentSnapshots;
    }

    /**
     * Records what a read-back of $paymentId showed, merged with the stored snapshot of the
     * same payment (see the class rules). Never throws.
     *
     * @param array<string, mixed> $payment The read-back.
     */
    public function record(Order $order, string $paymentId, CustomerStatus $status, array $payment): void
    {
        if (!$this->orders instanceof StoresPaymentSnapshots || $order->latestPaymentId() !== $paymentId) {
            return;
        }
        try {
            $requested = Decimal::field($payment, 'amount');
            $received = Decimal::field($payment, 'amountPaid');
            if ($received !== null && !Decimal::isPositive($received) && \in_array($status, [CustomerStatus::Underpaid, CustomerStatus::UnderReview], true)) {
                // Held for money that an earlier read showed: a zero now is a stale read, not a figure.
                $received = null;
            }
            $currency = $payment['currency'] ?? null;
            $previous = $this->stored($order->id);
            if ($previous !== null && $previous->paymentId === $paymentId) {
                if (\in_array($previous->status, self::MONEY_STATUSES, true) && !\in_array($status, self::MONEY_STATUSES, true)) {
                    $status = $previous->status;
                }
                $requested ??= $previous->requested;
                if ($previous->received !== null && ($received === null || Decimal::compare($previous->received, $received) > 0)) {
                    $received = $previous->received;
                }
                $currency = \is_string($currency) && $currency !== '' ? $currency : $previous->coin;
            }
            $snapshot = new PaymentSnapshot(
                $paymentId,
                $status,
                $requested,
                $received,
                \is_string($currency) ? $currency : null,
                $this->clock->now()->getTimestamp(),
            );
            $this->orders->saveLiddieSnapshot($order->id, $snapshot->toJson());
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Could not record the last confirmed Liddie payment state: ' . $e::class, ['orderId' => $order->id, 'paymentId' => $paymentId]);
        }
    }

    /** The last confirmed state of the order's latest payment, or null (see the class rules). Never throws. */
    public function forOrder(Order $order): ?PaymentSnapshot
    {
        $latest = $order->latestPaymentId();
        if ($latest === null) {
            return null;
        }
        $snapshot = $this->stored($order->id);

        return $snapshot !== null && $snapshot->paymentId === $latest ? $snapshot : null;
    }

    /** forOrder() by order id, for an admin panel. Never throws. */
    public function load(string $orderId): ?PaymentSnapshot
    {
        try {
            $order = $this->orders->find($orderId);
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Could not load the order for its last confirmed Liddie payment state: ' . $e::class, ['orderId' => $orderId]);

            return null;
        }

        return $order === null ? null : $this->forOrder($order);
    }

    private function stored(string $orderId): ?PaymentSnapshot
    {
        if (!$this->orders instanceof StoresPaymentSnapshots) {
            return null;
        }
        try {
            return PaymentSnapshot::fromJson($this->orders->loadLiddieSnapshot($orderId));
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Could not read the last confirmed Liddie payment state: ' . $e::class, ['orderId' => $orderId]);

            return null;
        }
    }
}
