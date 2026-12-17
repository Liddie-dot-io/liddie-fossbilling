<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PublishedMinimums;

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
     * Most recent invoices with a Liddie payment, review first. paymentStatus/paymentLabel name
     * the state of the invoice's Liddie payment (core status word), which is not the invoice's
     * own state: a payment can settle on an invoice that was already closed.
     *
     * @return list<array{invoiceId: int, state: string, needsReview: bool, fulfilmentDue: bool, paymentIds: list<string>, paidBy: ?string, updatedAt: string, notes: list<array{note: string, at: string}>, paymentStatus: string, paymentLabel: string}>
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
            $paidBy = \is_string($row['paid_by_payment_id'] ?? null) ? $row['paid_by_payment_id'] : null;
            $keys = array_map(static fn (array $r): string => Row::str($r['event_key']), $this->db->fetchAll('SELECT event_key FROM liddie_event WHERE event_key LIKE ?', ['liddie:' . $invoiceId . ':%']));
            $needsReview = Row::int($row['needs_review']) === 1;
            $status = self::paymentStatus($invoiceId, Row::str($row['state']), $paidBy ?? ($payments === [] ? null : $payments[\count($payments) - 1]), $keys, $needsReview);
            $result[] = [
                'invoiceId' => $invoiceId,
                'state' => Row::str($row['state']),
                'needsReview' => $needsReview,
                'fulfilmentDue' => $row['state'] === InvoiceOrderStore::STATE_PAID && $row['fulfilment'] === InvoiceOrderStore::FULFILMENT_DUE,
                'paymentIds' => $payments,
                'paidBy' => $paidBy,
                'updatedAt' => Row::str($row['updated_at']),
                'notes' => $notes,
                'paymentStatus' => $status->value,
                'paymentLabel' => Text::statusLabel($status),
            ];
        }

        return $result;
    }

    /**
     * The state of the invoice's Liddie payment (the one that paid it, else the latest), from
     * the settlement notes the core recorded for that payment (event keys
     * liddie:<invoice>:<outcome>:<payment>). A local read: no Liddie request on the admin page.
     * A full settlement wins over an earlier expiry (a late deposit settles an expired payment).
     * A row flagged for review without a core outcome (a payment that settled on an invoice
     * FOSSBilling had already closed, so it was not credited) is under review, not awaiting payment.
     *
     * @param list<string> $eventKeys
     */
    public static function paymentStatus(int $invoiceId, string $state, ?string $paymentId, array $eventKeys, bool $needsReview = false): CustomerStatus
    {
        if ($state === InvoiceOrderStore::STATE_PAID) {
            return CustomerStatus::Paid;
        }
        $outcomes = [];
        if ($paymentId !== null) {
            $prefix = 'liddie:' . $invoiceId . ':';
            foreach ($eventKeys as $key) {
                $parts = str_starts_with($key, $prefix) ? explode(':', substr($key, \strlen($prefix))) : [];
                if (($parts[1] ?? null) === $paymentId) {
                    $outcomes[$parts[0]] = true;
                }
            }
        }
        foreach ([
            'paid' => CustomerStatus::Paid,
            'orphan' => CustomerStatus::Paid,
            'extra' => CustomerStatus::Paid,
            'underpaid' => CustomerStatus::Underpaid,
            'review' => CustomerStatus::UnderReview,
            'partial' => CustomerStatus::PartiallyPaid,
            'expired' => CustomerStatus::Expired,
            'cancelled' => CustomerStatus::Cancelled,
        ] as $outcome => $status) {
            if (isset($outcomes[$outcome])) {
                return $status;
            }
        }

        return $state === InvoiceOrderStore::STATE_ON_HOLD || $needsReview ? CustomerStatus::UnderReview : CustomerStatus::AwaitingPayment;
    }
    /**
     * The FOSSBilling status of each invoice (unpaid, paid, refunded, canceled), shown next to
     * the Liddie payment state: the two answer different questions and can differ.
     *
     * @param list<int> $invoiceIds
     * @return array<int, string>
     */
    public function invoiceStatuses(array $invoiceIds): array
    {
        $ids = array_values(array_unique(array_filter($invoiceIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $statuses = [];
        $rows = $this->db->fetchAll('SELECT id, status FROM invoice WHERE id IN (' . implode(', ', array_fill(0, \count($ids), '?')) . ')', $ids);
        foreach ($rows as $row) {
            $statuses[Row::int($row['id'] ?? null)] = Row::str($row['status'] ?? null);
        }

        return $statuses;
    }

    /**
     * The coins offered at checkout for the admin summary: the core term-table name and the
     * minimum line from the same source as the payment page (the core prefetch). The figure is
     * in the store's invoice currency when Liddie stated it or its rate is known; before that,
     * a store invoicing in another currency than USD sees the published USD figure, which is
     * what Liddie publishes (payers never see a USD figure on a EUR invoice).
     *
     * @param list<string> $coins
     * @return list<array{code: string, name: string, minimum: ?string}>
     */
    public static function offeredCurrencies(array $coins, ?PublishedMinimums $minimums, string $storeCurrency): array
    {
        $result = [];
        foreach ($coins as $coin) {
            $line = null;
            if ($minimums !== null) {
                $amount = $minimums->threshold($coin, $storeCurrency)->amount;
                $usd = $minimums->usdMinimum($coin);
                $line = $amount !== null ? Text::minimumLine($amount, strtoupper($storeCurrency)) : ($usd !== null ? Text::minimumLine($usd, 'USD') : null);
            }
            $result[] = [
                'code' => $coin,
                'name' => CoinCatalogue::label($coin),
                'minimum' => $line,
            ];
        }

        return $result;
    }
}
