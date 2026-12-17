<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Billing;

/**
 * The FOSSBilling side of an invoice: read it, and apply a verified Liddie payment to it.
 */
interface InvoiceBilling
{
    public function invoice(int $invoiceId): ?InvoiceSnapshot;

    /**
     * Apply a settled Liddie payment to the invoice through FOSSBilling's own transaction
     * processing: record (or complete) the transaction, credit the client with the invoice
     * total and pay the invoice from that credit, exactly like the bundled gateways do.
     *
     * Idempotent: called again for the same invoice and payment it never credits twice
     * (the caller holds the per-invoice lock). Returns the FOSSBilling transaction id.
     *
     * Before the first credit it re-reads the invoice: it must still be unpaid, and its total
     * and currency must equal the ones the payment was verified against. Otherwise nothing is
     * credited and InvoiceNotPayable is raised.
     *
     * @param int|null $transactionId The FOSSBilling transaction of the current IPN request, if any.
     * @param string|null $verifiedTotal The invoice total ("49.90") the payment was bound to; null for rows from before 0.1.1.
     * @param string|null $verifiedCurrency The invoice currency the payment was bound to; null for rows from before 0.1.1.
     * @throws InvoiceNotPayable when the invoice can no longer take this payment; nothing was credited.
     * @throws \Throwable when FOSSBilling could not complete it; the caller retries later.
     */
    public function applyPayment(int $invoiceId, string $paymentId, int $gatewayId, ?int $transactionId, ?string $verifiedTotal, ?string $verifiedCurrency): int;
}
