<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;

/**
 * Persistence of platform orders, implemented by each adapter.
 *
 * Every state change is a compare-and-set executed by the database in ONE statement
 * (for example `UPDATE orders SET status = 'paid', liddie_paid_by = :pid WHERE id = :id
 * AND status IN ('pending', 'on-hold')` and "changed" = affected rows === 1). A
 * read-then-write in PHP is NOT acceptable: two webhook deliveries processed at the
 * same moment would both see "pending" and fulfil twice.
 */
interface OrderStore
{
    /** Load an order by its internal id; null when it does not exist. */
    public function find(string $orderId): ?Order;

    /**
     * Attach a Liddie payment id to the order (append, idempotent: attaching an id that
     * is already attached changes nothing). Must be durable before the payer is
     * redirected to the hosted checkout.
     */
    public function attachPayment(string $orderId, string $paymentId): void;

    /**
     * Pending|OnHold -> Paid, recording $paymentId as the payment that paid it.
     * Run the platform's "payment complete" side effects (stock, emails) only when this
     * call made the change.
     *
     * @return bool true only if THIS call changed the state.
     */
    public function markPaid(string $orderId, string $paymentId): bool;

    /**
     * A person must look at this order. Two effects:
     * - ALWAYS record a durable "needs review" flag on the order (order meta or a column),
     *   in every state, including Paid: a repeat deposit or a second payment can arrive
     *   for an order that is already paid, and the merchant must see it;
     * - Pending -> OnHold (the platform's "on hold" / "payment review" status), as a
     *   compare-and-set. Other states are left as they are.
     *
     * @return bool true only if THIS call changed the state.
     */
    public function holdForReview(string $orderId): bool;

    /** Add a private note for the merchant (never shown to the payer). */
    public function addNote(string $orderId, string $note): void;

    /**
     * Orders in Pending or OnHold that have at least one attached payment and were
     * created at or after $createdAfter, least recently checked first. Used by the
     * scheduled reconcile.
     *
     * @return list<Order>
     */
    public function findAwaitingPayment(\DateTimeImmutable $createdAfter, int $limit): array;

    /** Record when the reconcile last read this order's payments (orders findAwaitingPayment()). */
    public function markChecked(string $orderId, \DateTimeImmutable $checkedAt): void;
}
