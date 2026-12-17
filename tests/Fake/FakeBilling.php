<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Billing\InvoiceBilling;
use LiddieFOSSBilling\Billing\InvoiceNotPayable;
use LiddieFOSSBilling\Billing\InvoiceSnapshot;

/**
 * FOSSBilling's invoice side, in memory. applyPayment() records every call and can be told
 * to fail, so the tests can model a crash between the paid transition and the credit. Like
 * the real FossInvoiceBilling it never credits an invoice that is no longer unpaid, or whose
 * total or currency differs from the verified one.
 */
final class FakeBilling implements InvoiceBilling
{
    /** @var array<int, InvoiceSnapshot> */
    private array $invoices = [];

    /** @var list<array{invoiceId: int, paymentId: string, gatewayId: int, transactionId: ?int, verifiedTotal: ?string, verifiedCurrency: ?string}> */
    public array $applied = [];

    /** How many of the next applyPayment() calls throw. */
    public int $failNext = 0;

    private int $nextTransactionId = 100;

    public function add(int $invoiceId, string $total = '49.90', string $currency = 'USD', string $status = InvoiceSnapshot::UNPAID): void
    {
        $this->invoices[$invoiceId] = new InvoiceSnapshot($invoiceId, Fixtures::hashOf($invoiceId), $status, $currency, $total, 1);
    }

    public function setTotal(int $invoiceId, string $total): void
    {
        $current = $this->invoices[$invoiceId] ?? throw new \LogicException('unknown invoice');
        $this->invoices[$invoiceId] = new InvoiceSnapshot($current->id, $current->hash, $current->status, $current->currency, $total, $current->clientId);
    }

    public function setStatus(int $invoiceId, string $status): void
    {
        $current = $this->invoices[$invoiceId] ?? throw new \LogicException('unknown invoice');
        $this->invoices[$invoiceId] = new InvoiceSnapshot($current->id, $current->hash, $status, $current->currency, $current->total, $current->clientId);
    }

    public function invoice(int $invoiceId): ?InvoiceSnapshot
    {
        return $this->invoices[$invoiceId] ?? null;
    }

    public function applyPayment(int $invoiceId, string $paymentId, int $gatewayId, ?int $transactionId, ?string $verifiedTotal, ?string $verifiedCurrency): int
    {
        if ($this->failNext > 0) {
            $this->failNext--;

            throw new \RuntimeException('simulated FOSSBilling failure while applying the payment');
        }
        $invoice = $this->invoices[$invoiceId] ?? throw new \RuntimeException('Invoice not found');
        $alreadyCredited = array_filter($this->applied, static fn (array $a): bool => $a['invoiceId'] === $invoiceId && $a['paymentId'] === $paymentId) !== [];
        if ($alreadyCredited) {
            return $transactionId ?? $this->nextTransactionId;
        }
        if (!$invoice->isUnpaid()) {
            throw new InvoiceNotPayable('the FOSSBilling invoice is ' . $invoice->status . ', not unpaid');
        }
        if ($verifiedTotal !== null && $verifiedTotal !== $invoice->total) {
            throw new InvoiceNotPayable('the invoice total changed');
        }
        if ($verifiedCurrency !== null && $verifiedCurrency !== $invoice->currency) {
            throw new InvoiceNotPayable('the invoice currency changed');
        }
        $this->applied[] = ['invoiceId' => $invoiceId, 'paymentId' => $paymentId, 'gatewayId' => $gatewayId, 'transactionId' => $transactionId, 'verifiedTotal' => $verifiedTotal, 'verifiedCurrency' => $verifiedCurrency];
        $this->setStatus($invoiceId, InvoiceSnapshot::PAID);

        return $transactionId ?? $this->nextTransactionId++;
    }

    /** How many times a payment was applied (credited) to the invoice. */
    public function credits(int $invoiceId): int
    {
        return \count(array_filter($this->applied, static fn (array $a): bool => $a['invoiceId'] === $invoiceId));
    }
}
