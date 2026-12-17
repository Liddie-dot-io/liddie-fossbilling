<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Store\InvoiceOrderStore;

/**
 * Read-only figures and lists for the Liddie admin page. Shows payment ids and merchant
 * notes, never a key or a secret.
 */
final class Dashboard
{
    public function __construct(private readonly Database $db)
    {
        Schema::ensure($db);
    }

    /** @return array{awaiting: int, review: int, paid: int, due: int} */
    public function counts(): array
    {
        $row = $this->db->fetchRow(
            'SELECT '
            . 'SUM(CASE WHEN state IN (?, ?) THEN 1 ELSE 0 END) AS awaiting, '
            . 'SUM(CASE WHEN needs_review = 1 THEN 1 ELSE 0 END) AS review, '
            . 'SUM(CASE WHEN state = ? THEN 1 ELSE 0 END) AS paid, '
            . 'SUM(CASE WHEN state = ? AND fulfilment = ? THEN 1 ELSE 0 END) AS due '
            . 'FROM liddie_invoice',
            [InvoiceOrderStore::STATE_PENDING, InvoiceOrderStore::STATE_ON_HOLD, InvoiceOrderStore::STATE_PAID, InvoiceOrderStore::STATE_PAID, InvoiceOrderStore::FULFILMENT_DUE],
        ) ?? [];

        return [
            'awaiting' => Row::int($row['awaiting'] ?? null),
            'review' => Row::int($row['review'] ?? null),
            'paid' => Row::int($row['paid'] ?? null),
            'due' => Row::int($row['due'] ?? null),
        ];
    }

    /**
     * Most recent invoices with a Liddie payment, review first.
     *
     * @return list<array{invoiceId: int, state: string, needsReview: bool, fulfilmentDue: bool, paymentIds: list<string>, paidBy: ?string, updatedAt: string, notes: list<array{note: string, at: string}>}>
     */
    public function recent(int $limit = 25): array
    {
        $rows = $this->db->fetchAll(
            'SELECT invoice_id, state, needs_review, fulfilment, paid_by_payment_id, updated_at FROM liddie_invoice '
            . 'ORDER BY needs_review DESC, updated_at DESC LIMIT ' . max(1, min(100, $limit)),
        );
        $result = [];
        foreach ($rows as $row) {
            $invoiceId = Row::int($row['invoice_id']);
            $payments = array_map(static fn (array $r): string => Row::str($r['payment_id']), $this->db->fetchAll('SELECT payment_id FROM liddie_payment WHERE invoice_id = ? ORDER BY id ASC', [$invoiceId]));
            $notes = array_map(
                static fn (array $r): array => ['note' => Row::str($r['note']), 'at' => Row::str($r['created_at'])],
                $this->db->fetchAll('SELECT note, created_at FROM liddie_note WHERE invoice_id = ? ORDER BY id DESC LIMIT 5', [$invoiceId]),
            );
            $result[] = [
                'invoiceId' => $invoiceId,
                'state' => Row::str($row['state']),
                'needsReview' => Row::int($row['needs_review']) === 1,
                'fulfilmentDue' => $row['state'] === InvoiceOrderStore::STATE_PAID && $row['fulfilment'] === InvoiceOrderStore::FULFILMENT_DUE,
                'paymentIds' => $payments,
                'paidBy' => \is_string($row['paid_by_payment_id'] ?? null) ? $row['paid_by_payment_id'] : null,
                'updatedAt' => Row::str($row['updated_at']),
                'notes' => $notes,
            ];
        }

        return $result;
    }
}
