<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Billing;

/**
 * Raised by InvoiceBilling::applyPayment() when the FOSSBilling invoice can no longer take
 * the Liddie payment: it is no longer unpaid (cancelled, refunded, paid by credits or by an
 * administrator), or its total or currency is not the one the payment was verified against.
 * Nothing was credited. The caller releases the paid transition and flags the invoice for
 * review, so the merchant decides (refund the payer, or apply it by hand).
 */
final class InvoiceNotPayable extends \RuntimeException
{
}
