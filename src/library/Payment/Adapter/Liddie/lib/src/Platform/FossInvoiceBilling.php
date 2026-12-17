<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Platform;

use LiddieFOSSBilling\Billing\InvoiceBilling;
use LiddieFOSSBilling\Billing\InvoiceMoney;
use LiddieFOSSBilling\Billing\InvoiceNotPayable;
use LiddieFOSSBilling\Billing\InvoiceSnapshot;
use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;

/**
 * FOSSBilling's invoice and payment services behind the InvoiceBilling port.
 *
 * A verified Liddie payment is applied the way FOSSBilling's bundled gateways do it: a
 * transaction record, a client credit of the invoice total, then the invoice is paid from
 * that credit (which runs FOSSBilling's own "payment received" events and provisioning).
 * Every step checks what is already done, so a retry after a failure never credits twice.
 */
final class FossInvoiceBilling implements InvoiceBilling
{
    public const BALANCE_TYPE = 'transaction';

    /** @param \ArrayAccess<string, mixed> $di FOSSBilling's dependency container. */
    public function __construct(private readonly \ArrayAccess $di, private readonly Database $db)
    {
    }

    public function invoice(int $invoiceId): ?InvoiceSnapshot
    {
        $model = $this->service('db')->load('Invoice', $invoiceId);
        if (!\is_object($model) || !isset($model->id)) {
            return null;
        }
        return new InvoiceSnapshot(
            (int) $model->id,
            (string) $model->hash,
            (string) $model->status,
            strtoupper((string) $model->currency),
            InvoiceMoney::total($this->invoiceService()->getTotalWithTax($model)),
            (int) $model->client_id,
        );
    }

    public function applyPayment(int $invoiceId, string $paymentId, int $gatewayId, ?int $transactionId, ?string $verifiedTotal, ?string $verifiedCurrency): int
    {
        $invoice = $this->service('db')->getExistingModelById('Invoice', $invoiceId, 'Invoice not found');
        $invoiceService = $this->invoiceService();
        $amount = InvoiceMoney::total($invoiceService->getTotalWithTax($invoice));
        $currency = strtoupper((string) $invoice->currency);
        $client = $this->service('db')->getExistingModelById('Client', (int) $invoice->client_id, 'Client not found');

        // Idempotent per (invoice, Liddie payment), not per FOSSBilling transaction: a retry after a
        // crash between the credit and the adapter's bookkeeping arrives without the transaction id
        // (or with the id of a new IPN request) and must find the credit already made.
        $creditedTx = $this->db->fetchRow(
            'SELECT t.id FROM transaction t JOIN client_balance b ON b.type = ? AND b.rel_id = t.id WHERE t.invoice_id = ? AND t.txn_id = ? ORDER BY t.id ASC LIMIT 1',
            [self::BALANCE_TYPE, $invoiceId, $paymentId],
        );
        if ($creditedTx !== null) {
            $transactionId = Row::int($creditedTx['id'] ?? null);
        } else {
            // Nothing credited yet: the invoice must still be the one the payment was verified
            // against. A cancelled, refunded or already paid invoice, or one whose total changed
            // since, is never credited: the merchant reviews it instead.
            if ((string) $invoice->status !== InvoiceSnapshot::UNPAID) {
                throw new InvoiceNotPayable(sprintf('the FOSSBilling invoice is %s, not unpaid', preg_replace('/[^a-z_]/', '', strtolower((string) $invoice->status))));
            }
            if ($verifiedTotal !== null && $verifiedTotal !== $amount) {
                throw new InvoiceNotPayable(sprintf('the invoice total changed to %s %s after the payment was verified for %s %s', $amount, self::code($currency), $verifiedTotal, self::code($verifiedCurrency ?? $currency)));
            }
            if ($verifiedCurrency !== null && $verifiedCurrency !== $currency) {
                throw new InvoiceNotPayable(sprintf('the invoice currency changed to %s after the payment was verified in %s', self::code($currency), self::code($verifiedCurrency)));
            }
            // FOSSBilling pays an invoice from the client's credit, which is kept in the client's
            // currency: with another currency the credit cannot pay it. A person applies it.
            if (strtoupper((string) $client->currency) !== $currency) {
                throw new InvoiceNotPayable(sprintf('the client account is in %s but the invoice is in %s, so FOSSBilling cannot pay the invoice from the client credit', self::code(strtoupper((string) $client->currency)), self::code($currency)));
            }
            $transactionId = $this->transaction($invoiceId, $paymentId, $gatewayId, $transactionId, $amount, $currency);

            $this->service('mod_service')('client')->addFunds(
                $client,
                $amount,
                sprintf('Liddie payment %s for invoice #%d', $paymentId, $invoiceId),
                ['type' => self::BALANCE_TYPE, 'rel_id' => $transactionId],
            );
        }

        $fresh = $this->service('db')->getExistingModelById('Invoice', $invoiceId, 'Invoice not found');
        if ((string) $fresh->status === InvoiceSnapshot::UNPAID) {
            if ($invoiceService->isInvoiceTypeDeposit($fresh)) {
                $invoiceService->markAsPaid($fresh);
            } else {
                if (!$fresh->approved) {
                    $invoiceService->approveInvoice($fresh, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($fresh);
            }
            $after = $this->db->fetchRow('SELECT status FROM invoice WHERE id = ?', [$invoiceId]);
            if (($after['status'] ?? null) !== InvoiceSnapshot::PAID) {
                throw new \RuntimeException('The Liddie payment was credited to the client but FOSSBilling did not mark the invoice as paid');
            }
        }

        $this->db->execute(
            'UPDATE transaction SET status = ?, error = NULL, error_code = NULL, updated_at = ? WHERE id = ?',
            ['processed', date('Y-m-d H:i:s'), $transactionId],
        );

        return $transactionId;
    }

    /** The FOSSBilling transaction that records this payment: the current IPN one, or a new one. */
    private function transaction(int $invoiceId, string $paymentId, int $gatewayId, ?int $transactionId, string $amount, string $currency): int
    {
        $now = date('Y-m-d H:i:s');
        if ($transactionId === null) {
            // A row an earlier, interrupted attempt created for this payment (no credit yet).
            $earlier = $this->db->fetchRow('SELECT id FROM transaction WHERE invoice_id = ? AND txn_id = ? AND gateway_id = ? ORDER BY id ASC LIMIT 1', [$invoiceId, $paymentId, $gatewayId]);
            $transactionId = $earlier === null ? null : Row::int($earlier['id'] ?? null);
        }
        if ($transactionId === null || $transactionId === 0) {
            // Not through FOSSBilling's TransactionService::create(): its IPN-hash dedupe would
            // match every record created without a request and return another invoice's row.
            $tx = $this->service('db')->dispense('Transaction');
            $tx->gateway_id = $gatewayId;
            $tx->invoice_id = $invoiceId;
            $tx->txn_id = $paymentId;
            $tx->status = 'processing';
            $tx->ipn = json_encode(['source' => 'liddie-reconcile', 'payment_id' => $paymentId], JSON_THROW_ON_ERROR);
            $tx->note = 'Recorded by Liddie after reading the payment back from Liddie (scheduled check or the payer returning from the checkout).';
            $tx->created_at = $now;
            $tx->updated_at = $now;
            $transactionId = (int) $this->service('db')->store($tx);
        }
        $this->db->execute(
            'UPDATE transaction SET invoice_id = ?, gateway_id = ?, txn_id = ?, txn_status = ?, amount = ?, currency = ?, type = ?, updated_at = ? WHERE id = ?',
            [$invoiceId, $gatewayId, $paymentId, 'complete', $amount, $currency, 'payment', $now, $transactionId],
        );

        return $transactionId;
    }

    /** A currency code for a note: three letters, or "an unknown currency". */
    private static function code(string $currency): string
    {
        return preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : 'an unknown currency';
    }

    private function invoiceService(): object
    {
        $service = $this->service('mod_service')('Invoice');
        if (!\is_object($service)) {
            throw new \RuntimeException('The FOSSBilling invoice service is not available');
        }

        return $service;
    }

    private function service(string $name): mixed
    {
        return $this->di[$name];
    }
}
