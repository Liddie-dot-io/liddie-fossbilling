<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

/**
 * Optional capability of an OrderStore: close an order whose only open payment attempt
 * ended (expired or cancelled) with nothing received, so the platform stops reserving its
 * stock and stops listing it as awaiting payment.
 *
 * The core calls it only when the read-back says the order's LATEST payment is expired,
 * cancelled or failed AND its exact amount received is zero. The close is not final:
 * a late deposit can still settle that payment, so markPaid() must accept an order the
 * store closed (and findAwaitingPayment() must keep listing it for the reconcile).
 *
 * Like every state change, it is a compare-and-set executed by the database in one
 * statement: it changes only an order still awaiting payment and never one the merchant
 * moved by hand.
 */
interface ClosesUnpaidOrders
{
    /**
     * @param bool $expired true for an expired payment, false for a cancelled or failed one.
     * @return bool true only if THIS call closed the order.
     */
    public function closeUnpaid(string $orderId, string $paymentId, bool $expired): bool;
}
