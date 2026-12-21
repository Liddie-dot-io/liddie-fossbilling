<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Store;

use LiddieFOSSBilling\Billing\InvoiceBilling;
use LiddieFOSSBilling\Billing\InvoiceNotPayable;
use LiddieFOSSBilling\Billing\InvoiceSnapshot;
use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\StoresPaymentSnapshots;

/**
 * FOSSBilling invoices as the core's orders.
 *
 * The order id is the invoice id; the reference sent to Liddie as merchantOrderId is
 * "fb-<invoice id>". The adapter keeps its own payment state per invoice in
 * liddie_invoice, and the move to paid is ONE conditional UPDATE on that row, so two
 * concurrent or replayed deliveries can never both win. Only the winner (or a retry of a
 * winner whose FOSSBilling side effects did not finish) applies the payment to the
 * invoice, under a per-invoice lock, through InvoiceBilling.
 *
 * The move to paid also requires the FOSSBilling invoice itself to be unpaid: a settled
 * payment for an invoice that was cancelled, refunded or paid another way is never
 * credited. It is flagged for review with a note, and the core writes its own
 * "no longer awaiting payment" note. The total and currency read at the transition are
 * stored, and the credit is refused if the invoice changed before it was applied.
 *
 * It also keeps the last confirmed state of the invoice's latest Liddie payment
 * (StoresPaymentSnapshots, column liddie_invoice.liddie_snapshot): display only, for the
 * payment page and the admin page when Liddie cannot be read.
 */
final class InvoiceOrderStore implements OrderStore, StoresPaymentSnapshots
{
    public const REFERENCE_PREFIX = 'fb-';

    public const STATE_PENDING = 'pending';
    public const STATE_ON_HOLD = 'on_hold';
    public const STATE_PAID = 'paid';

    public const FULFILMENT_NONE = 'none';
    public const FULFILMENT_DUE = 'due';
    public const FULFILMENT_DONE = 'done';

    private const LOCK_SECONDS = 15;

    private ?int $currentTransactionId = null;

    public function __construct(
        private readonly Database $db,
        private readonly InvoiceBilling $billing,
        private readonly Clock $clock,
        private readonly int $gatewayId,
    ) {
        Schema::ensure($db);
    }

    /**
     * The FOSSBilling transaction of the IPN request being processed. When that request
     * pays the invoice, the payment is recorded on this transaction instead of a new one.
     */
    public function useTransaction(?int $transactionId): void
    {
        $this->currentTransactionId = $transactionId;
    }

    public static function reference(int $invoiceId): string
    {
        return self::REFERENCE_PREFIX . $invoiceId;
    }

    public function find(string $orderId): ?Order
    {
        $invoiceId = self::invoiceId($orderId);
        if ($invoiceId === null) {
            return null;
        }
        $invoice = $this->billing->invoice($invoiceId);
        if ($invoice === null) {
            return null;
        }
        $row = $this->row($invoiceId);
        $payments = array_map(
            static fn (array $r): string => Row::str($r['payment_id']),
            $this->db->fetchAll('SELECT payment_id FROM liddie_payment WHERE invoice_id = ? ORDER BY id ASC', [$invoiceId]),
        );
        $paidBy = $row !== null && \is_string($row['paid_by_payment_id'] ?? null) && $row['paid_by_payment_id'] !== '' ? $row['paid_by_payment_id'] : null;
        $amount = self::isChargeable($invoice->total) ? $invoice->total : '0.00';

        return new Order(
            (string) $invoiceId,
            self::reference($invoiceId),
            $amount,
            $invoice->currency,
            self::state($invoice, $row),
            $payments,
            $paidBy,
        );
    }

    public function attachPayment(string $orderId, string $paymentId): void
    {
        $invoiceId = $this->requireInvoiceId($orderId);
        $now = $this->now();
        $this->ensureRow($invoiceId, $now);
        $this->db->execute(
            $this->db->insertIgnore() . ' INTO liddie_payment (payment_id, invoice_id, created_at) VALUES (?, ?, ?)',
            [$paymentId, $invoiceId, $now],
        );
        $owner = $this->db->fetchRow('SELECT invoice_id FROM liddie_payment WHERE payment_id = ?', [$paymentId]);
        if ($owner === null || Row::int($owner['invoice_id']) !== $invoiceId) {
            throw new \RuntimeException('A Liddie payment id is already attached to another invoice');
        }
    }

    public function markPaid(string $orderId, string $paymentId): bool
    {
        $invoiceId = $this->requireInvoiceId($orderId);
        $invoice = $this->billing->invoice($invoiceId);
        if ($invoice !== null && $invoice->isUnpaid() && self::isChargeable($invoice->total)) {
            $changed = $this->db->execute(
                'UPDATE liddie_invoice SET state = ?, paid_by_payment_id = ?, paid_transitions = paid_transitions + 1, fulfilment = ?, paid_amount = ?, paid_currency = ?, updated_at = ? WHERE invoice_id = ? AND state IN (?, ?)',
                [self::STATE_PAID, $paymentId, self::FULFILMENT_DUE, $invoice->total, $invoice->currency, $this->now(), $invoiceId, self::STATE_PENDING, self::STATE_ON_HOLD],
            ) === 1;
            if ($changed) {
                return $this->completeFulfilment($invoiceId);
            }
        } elseif ($invoice !== null) {
            // Cancelled, refunded or paid by other means in FOSSBilling: never credit it. A
            // person decides (refund the payer, or apply the payment by hand).
            $this->flagNotPayable($invoiceId, $paymentId, sprintf('the FOSSBilling invoice is %s', self::statusWord($invoice->status)));
        }

        // Not the winner. If the winner was this same payment and FOSSBilling did not finish
        // applying it (a crash or a database error after the transition), finish it now:
        // a retried webhook or the reconcile must never leave a paid invoice unpaid.
        $row = $this->row($invoiceId);
        if ($row !== null && ($row['state'] ?? null) === self::STATE_PAID && ($row['paid_by_payment_id'] ?? null) === $paymentId && ($row['fulfilment'] ?? null) === self::FULFILMENT_DUE) {
            $this->completeFulfilment($invoiceId);
        }

        return false;
    }

    public function holdForReview(string $orderId): bool
    {
        $invoiceId = $this->requireInvoiceId($orderId);
        $now = $this->now();
        $this->ensureRow($invoiceId, $now);
        $this->db->execute('UPDATE liddie_invoice SET needs_review = 1, updated_at = ? WHERE invoice_id = ?', [$now, $invoiceId]);

        return $this->db->execute(
            'UPDATE liddie_invoice SET state = ?, updated_at = ? WHERE invoice_id = ? AND state = ?',
            [self::STATE_ON_HOLD, $now, $invoiceId, self::STATE_PENDING],
        ) === 1;
    }

    public function addNote(string $orderId, string $note): void
    {
        $invoiceId = $this->requireInvoiceId($orderId);
        if (preg_match(self::CORE_ORPHAN_NOTE, $note, $m) === 1) {
            // The core's note for a payment that settled on a closed order speaks of shipping
            // an order. On FOSSBilling the adapter has already written its own note for the same
            // payment (flagNotPayable): add the received amount to it instead of a second note.
            $merged = $this->db->execute(
                'UPDATE liddie_note SET note = REPLACE(note, ?, ?) WHERE invoice_id = ? AND note LIKE ?',
                ['Liddie payment ' . $m[1] . ' settled,', 'Liddie payment ' . $m[1] . ' settled in full (' . $m[2] . '),', $invoiceId, 'Liddie payment ' . $m[1] . ' settled, but%'],
            );
            if ($merged > 0) {
                return;
            }
            $note = self::notPayableNote($m[1], 'the FOSSBilling invoice is no longer unpaid', $m[2]);
        }
        $this->db->execute('INSERT INTO liddie_note (invoice_id, note, created_at) VALUES (?, ?, ?)', [$invoiceId, self::invoiceWording($note), $this->now()]);
    }

    /**
     * The shared core writes its merchant notes for shops (orders that are fulfilled or
     * shipped). FOSSBilling bills invoices that are marked as paid: the same notes in those
     * words. A phrase the map does not know is kept as it is.
     */
    public static function invoiceWording(string $note): string
    {
        return strtr($note, self::INVOICE_WORDING);
    }

    private const INVOICE_WORDING = [
        'The order was not fulfilled: review it' => 'The invoice was not marked as paid: review it',
        'The order was not fulfilled and the payer is not asked to pay the full total again: review it' => 'The invoice was not marked as paid and the payer is not asked to pay the full total again: review it',
        'The order was not fulfilled automatically.' => 'The invoice was not marked as paid automatically.',
        'The order is marked as paid.' => 'The invoice is marked as paid.',
        'for this order, which another payment already paid' => 'for this invoice, which another payment already paid',
        'was created for this order under another store id' => 'was created for this invoice under another store id',
        'then fulfil or refund the order by hand.' => 'then apply or refund it by hand.',
        'the payment fiat amount does not match the order total' => 'the payment amount does not match the invoice total',
        'the payment fiat currency does not match the order currency' => 'the payment currency does not match the invoice currency',
        'the payment is not one this order created' => 'the payment was not created for this invoice',
        'the payment order reference does not match the order' => 'the payment reference does not match the invoice',
        'an earlier payment of this order' => 'an earlier payment of this invoice',
    ];

    /** The shared core's wording for a settlement on an order that is no longer awaiting payment. */
    private const CORE_ORPHAN_NOTE = '/^Liddie payment ([0-9a-fA-F]{24}) settled in full \(([0-9.]{1,40} ?[A-Z0-9_]{0,20})\), but the order is no longer awaiting payment, so it was not marked as paid\. Review it: ship the order or refund the payer\.$/D';

    /**
     * The invoices the scheduled reconcile reads this run, in two lanes so none is starved
     * (core Port\OrderStore::findAwaitingPayment()). Invoices a webhook settled as Expired or
     * Underpaid stay pending or on hold and are never marked checked, so "never checked first,
     * lowest id first" let such a backlog fill every batch and a new invoice whose webhook was
     * lost waited forever:
     * - the first half of the batch goes to the NEWEST never-checked invoices, so a new invoice
     *   is read on the next run;
     * - the rest goes to the least recently checked (never checked counting as oldest, lowest id
     *   first), so every candidate, Expired and Underpaid ones included, is read within a bounded
     *   number of runs.
     */
    public function findAwaitingPayment(\DateTimeImmutable $createdAfter, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $fresh = $this->awaitingIds($createdAfter, intdiv($limit + 1, 2), 'i.checked_at IS NULL', 'i.invoice_id DESC', []);
        $rest = $this->awaitingIds($createdAfter, $limit - \count($fresh), '1 = 1', 'CASE WHEN i.checked_at IS NULL THEN 0 ELSE 1 END, i.checked_at ASC, i.invoice_id ASC', $fresh);
        $orders = [];
        foreach ([...$fresh, ...$rest] as $invoiceId) {
            $order = $this->find((string) $invoiceId);
            if ($order !== null && $order->state->canBecomePaid()) {
                $orders[] = $order;
            } elseif ($order !== null) {
                // Paid, cancelled or refunded in FOSSBilling: nothing left to reconcile.
                $this->markChecked((string) $invoiceId, $this->clock->now());
            }
        }

        return $orders;
    }

    /**
     * One lane of findAwaitingPayment(): pending or held invoices with a payment, created at or
     * after $createdAfter, matching $condition, in $order, without the ids of $exclude.
     *
     * @param 'i.checked_at IS NULL'|'1 = 1' $condition
     * @param list<int> $exclude
     * @return list<int>
     */
    private function awaitingIds(\DateTimeImmutable $createdAfter, int $limit, string $condition, string $order, array $exclude): array
    {
        if ($limit < 1) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT i.invoice_id FROM liddie_invoice i WHERE i.state IN (?, ?) AND i.created_at >= ? AND ' . $condition
            . ($exclude === [] ? '' : ' AND i.invoice_id NOT IN (' . implode(', ', array_fill(0, \count($exclude), '?')) . ')')
            . ' AND EXISTS (SELECT 1 FROM liddie_payment p WHERE p.invoice_id = i.invoice_id)'
            . ' ORDER BY ' . $order . ' LIMIT ' . $limit,
            [self::STATE_PENDING, self::STATE_ON_HOLD, self::format($createdAfter), ...$exclude],
        );

        return array_map(static fn (array $row): int => Row::int($row['invoice_id']), $rows);
    }

    public function markChecked(string $orderId, \DateTimeImmutable $checkedAt): void
    {
        $invoiceId = $this->requireInvoiceId($orderId);
        $this->db->execute('UPDATE liddie_invoice SET checked_at = ? WHERE invoice_id = ?', [self::format($checkedAt), $invoiceId]);
    }

    /**
     * Claim the payer-return read-back slot of an invoice: true at most once per cooldown
     * window, decided by one conditional UPDATE, so a burst of concurrent returns reads the
     * payment back once.
     */
    public function claimReturnCheck(int $invoiceId, int $cooldownSeconds): bool
    {
        $now = $this->clock->now();
        $this->ensureRow($invoiceId, self::format($now));

        return $this->db->execute(
            'UPDATE liddie_invoice SET return_checked_at = ? WHERE invoice_id = ? AND (return_checked_at IS NULL OR return_checked_at <= ?)',
            [self::format($now), $invoiceId, self::format($now->modify('-' . max(1, $cooldownSeconds) . ' seconds'))],
        ) === 1;
    }

    /**
     * Invoices the adapter moved to paid whose FOSSBilling side effects did not complete.
     * The scheduled job finishes them; the admin page shows them as an alert until then.
     *
     * @return list<int>
     */
    public function dueFulfilments(int $limit = 20): array
    {
        $rows = $this->db->fetchAll(
            'SELECT invoice_id FROM liddie_invoice WHERE state = ? AND fulfilment = ? ORDER BY updated_at ASC LIMIT ' . max(1, min(100, $limit)),
            [self::STATE_PAID, self::FULFILMENT_DUE],
        );

        return array_map(static fn (array $r): int => Row::int($r['invoice_id']), $rows);
    }

    /**
     * Finish applying a paid invoice whose FOSSBilling side effects are still due.
     *
     * Returns false when FOSSBilling refused the payment because the invoice changed or is no
     * longer unpaid (InvoiceNotPayable): the paid transition is then released, nothing was
     * credited and the invoice is flagged for review. Any other failure is thrown, the
     * fulfilment stays due and the webhook redelivery or the scheduled job retries it.
     */
    public function completeFulfilment(int $invoiceId): bool
    {
        $lock = 'fulfil:' . $invoiceId;
        if (!$this->db->acquireLock($lock, self::LOCK_SECONDS)) {
            throw new \RuntimeException('Another request is applying this Liddie payment; it will be retried');
        }
        try {
            $row = $this->row($invoiceId);
            if ($row === null || ($row['state'] ?? null) !== self::STATE_PAID || ($row['fulfilment'] ?? null) !== self::FULFILMENT_DUE) {
                return true;
            }
            $paymentId = Row::str($row['paid_by_payment_id']);
            $known = isset($row['fb_transaction_id']) ? Row::int($row['fb_transaction_id']) : null;
            $verifiedTotal = \is_string($row['paid_amount'] ?? null) && $row['paid_amount'] !== '' ? $row['paid_amount'] : null;
            $verifiedCurrency = \is_string($row['paid_currency'] ?? null) && $row['paid_currency'] !== '' ? $row['paid_currency'] : null;
            try {
                $transactionId = $this->billing->applyPayment($invoiceId, $paymentId, $this->gatewayId, $known ?: $this->currentTransactionId, $verifiedTotal, $verifiedCurrency);
            } catch (InvoiceNotPayable $e) {
                $this->releaseRefusedTransition($invoiceId, $paymentId, $e->getMessage());

                return false;
            }
            $this->db->execute(
                'UPDATE liddie_invoice SET fulfilment = ?, fb_transaction_id = ?, updated_at = ? WHERE invoice_id = ? AND fulfilment = ?',
                [self::FULFILMENT_DONE, $transactionId, $this->now(), $invoiceId, self::FULFILMENT_DUE],
            );

            return true;
        } finally {
            $this->db->releaseLock($lock);
        }
    }

    /**
     * Replace the invoice's stored snapshot text (the core writes about 200 bytes). A text
     * longer than the core ever writes is refused: the core logs the failure and keeps going.
     */
    public function saveLiddieSnapshot(string $orderId, string $snapshot): void
    {
        $invoiceId = $this->requireInvoiceId($orderId);
        if (\strlen($snapshot) > PaymentSnapshot::MAX_JSON_BYTES) {
            throw new \InvalidArgumentException('The Liddie payment snapshot is too long');
        }
        $now = $this->now();
        $this->ensureRow($invoiceId, $now);
        $this->db->execute('UPDATE liddie_invoice SET liddie_snapshot = ? WHERE invoice_id = ?', [$snapshot, $invoiceId]);
    }

    /** The invoice's stored snapshot text, or null when there is none (the core validates it). */
    public function loadLiddieSnapshot(string $orderId): ?string
    {
        $invoiceId = self::invoiceId($orderId);
        if ($invoiceId === null) {
            return null;
        }
        $row = $this->db->fetchRow('SELECT liddie_snapshot FROM liddie_invoice WHERE invoice_id = ?', [$invoiceId]);
        $value = $row['liddie_snapshot'] ?? null;

        return \is_string($value) && $value !== '' ? $value : null;
    }

    /** Clear the "needs review" flag after a person looked at the invoice. */
    public function clearReview(int $invoiceId): bool
    {
        return $this->db->execute('UPDATE liddie_invoice SET needs_review = 0, updated_at = ? WHERE invoice_id = ? AND needs_review = 1', [$this->now(), $invoiceId]) === 1;
    }

    /** @return array<string, mixed>|null */
    public function row(int $invoiceId): ?array
    {
        return $this->db->fetchRow('SELECT * FROM liddie_invoice WHERE invoice_id = ?', [$invoiceId]);
    }

    /** Which invoice a Liddie payment id belongs to, if this store created it. */
    public function invoiceOfPayment(string $paymentId): ?int
    {
        $row = $this->db->fetchRow('SELECT invoice_id FROM liddie_payment WHERE payment_id = ?', [$paymentId]);

        return $row === null ? null : Row::int($row['invoice_id']);
    }

    /** @param array<string, mixed>|null $row */
    private static function state(InvoiceSnapshot $invoice, ?array $row): OrderState
    {
        $state = $row['state'] ?? self::STATE_PENDING;
        if ($state === self::STATE_PAID) {
            return OrderState::Paid;
        }
        // Paid by other means (credits, an administrator), cancelled or refunded: the core
        // must not touch it, and a settling Liddie payment is reported for review.
        if (!$invoice->isUnpaid()) {
            return OrderState::Other;
        }

        return $state === self::STATE_ON_HOLD ? OrderState::OnHold : OrderState::Pending;
    }

    /**
     * FOSSBilling refused to take the payment after the paid transition (nothing credited):
     * back to "on hold", flagged for review, with a note that says why.
     */
    private function releaseRefusedTransition(int $invoiceId, string $paymentId, string $reason): void
    {
        $now = $this->now();
        $released = $this->db->execute(
            'UPDATE liddie_invoice SET state = ?, paid_by_payment_id = NULL, paid_transitions = paid_transitions - 1, fulfilment = ?, paid_amount = NULL, paid_currency = NULL, needs_review = 1, updated_at = ? '
            . 'WHERE invoice_id = ? AND state = ? AND paid_by_payment_id = ? AND fulfilment = ?',
            [self::STATE_ON_HOLD, self::FULFILMENT_NONE, $now, $invoiceId, self::STATE_PAID, $paymentId, self::FULFILMENT_DUE],
        ) === 1;
        if ($released) {
            $this->addNote((string) $invoiceId, self::notPayableNote($paymentId, $reason));
        }
    }

    /** A settled payment arrived for an invoice FOSSBilling no longer considers unpaid. */
    private function flagNotPayable(int $invoiceId, string $paymentId, string $reason): void
    {
        $now = $this->now();
        $this->ensureRow($invoiceId, $now);
        $flagged = $this->db->execute(
            'UPDATE liddie_invoice SET needs_review = 1, updated_at = ? WHERE invoice_id = ? AND state IN (?, ?) AND needs_review = 0',
            [$now, $invoiceId, self::STATE_PENDING, self::STATE_ON_HOLD],
        ) === 1;
        if ($flagged) {
            $this->addNote((string) $invoiceId, self::notPayableNote($paymentId, $reason));
        }
    }

    private static function notPayableNote(string $paymentId, string $reason, ?string $received = null): string
    {
        return sprintf(
            'Liddie payment %s settled%s, but it was not credited to the client because %s. Review it: refund the payer, or apply the payment by hand.',
            $paymentId,
            $received === null ? '' : ' in full (' . $received . ')',
            $reason,
        );
    }

    private static function statusWord(string $status): string
    {
        $word = preg_replace('/[^a-z_]/', '', strtolower($status));

        return $word === null || $word === '' ? 'not unpaid' : $word;
    }

    private function ensureRow(int $invoiceId, string $now): void
    {
        $this->db->execute(
            $this->db->insertIgnore() . ' INTO liddie_invoice (invoice_id, gateway_id, state, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
            [$invoiceId, $this->gatewayId, self::STATE_PENDING, $now, $now],
        );
    }

    private function requireInvoiceId(string $orderId): int
    {
        return self::invoiceId($orderId) ?? throw new \InvalidArgumentException('Not a FOSSBilling invoice id');
    }

    private static function invoiceId(string $orderId): ?int
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/D', $orderId) !== 1) {
            return null;
        }

        return (int) $orderId;
    }

    private static function isChargeable(string $total): bool
    {
        return preg_match('/^\d{1,12}\.\d{2}$/D', $total) === 1 && $total !== '0.00';
    }

    private function now(): string
    {
        return self::format($this->clock->now());
    }

    private static function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
