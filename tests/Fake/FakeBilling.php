<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Billing\InvoiceBilling;
use LiddieFOSSBilling\Billing\InvoiceSnapshot;

/**
 * FOSSBilling's invoice side, in memory. applyPayment() records every call and can be told
 * to fail, so the tests can model a crash between the paid transition and the credit.
 */
final class FakeBilling implements InvoiceBilling
{
    /** @var array<int, InvoiceSnapshot> */
    private array $invoices = [];

    /** @var list<array{invoiceId: int, paymentId: string, gatewayId: int, transactionId: ?int}> */
    public array $applied = [];

    /** How many of the next applyPayment() calls throw. */
    public int $failNext = 0;

    private int $nextTransactionId = 100;

    public function add(int $invoiceId, string $total = '49.90', string $currency = 'USD', string $status = InvoiceSnapshot::UNPAID): void
    {
        $this->invoices[$invoiceId] = new InvoiceSnapshot($invoiceId, Fixtures::hashOf($invoiceId), $status, $currency, $total, 1);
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

    public function applyPayment(int $invoiceId, string $paymentId, int $gatewayId, ?int $transactionId): int
    {
        if ($this->failNext > 0) {
            $this->failNext--;

            throw new \RuntimeException('simulated FOSSBilling failure while applying the payment');
        }
        $this->applied[] = ['invoiceId' => $invoiceId, 'paymentId' => $paymentId, 'gatewayId' => $gatewayId, 'transactionId' => $transactionId];
        $this->setStatus($invoiceId, InvoiceSnapshot::PAID);

        return $transactionId ?? $this->nextTransactionId++;
    }

    /** How many times a payment was applied (credited) to the invoice. */
    public function credits(int $invoiceId): int
    {
        return \count(array_filter($this->applied, static fn (array $a): bool => $a['invoiceId'] === $invoiceId));
    }
}
