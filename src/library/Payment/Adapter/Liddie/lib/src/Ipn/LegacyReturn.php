<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Ipn;

use LiddieFOSSBilling\Checkout\CheckoutFlow;

/**
 * The return of a payment started before 0.2.1. Those payments keep the return address they
 * were created with, FOSSBilling's ipn.php (`...&invoice_hash=...&redirect=1`), and ipn.php
 * sends the payer to the bare invoice page ("Payment methods", status Unpaid), which states
 * nothing about the Liddie payment.
 *
 * Once the adapter has handled such a return (the invoice hash matched in constant time and
 * the payment was read back, or the cooldown applied), the payer is sent instead to the Liddie
 * payment page of that invoice with the return marker, the same page new payments return to:
 * it states the payment (paid, being confirmed, partially paid with Continue to payment,
 * expired or cancelled with the coins to pay again). That page does not read the payment
 * again within the cooldown; it uses the state just recorded.
 *
 * Only the live ipn.php request that asked for a redirect is answered this way: never a
 * webhook, never a refused return (ipn.php keeps its own answer), never the same transaction
 * reprocessed later by an administrator or the scheduled check.
 */
final class LegacyReturn
{
    /**
     * @param array<array-key, mixed> $liveQuery The query string of the request being served now.
     * @param string $scriptName The script serving it ($_SERVER['SCRIPT_NAME']).
     * @param string|null $paymentPageUrl The Liddie payment page of $result's invoice (invoice/banklink/<hash>/<gateway>), null when unknown.
     * @return string|null Where to send the payer, or null to leave ipn.php's answer as it is.
     */
    public static function target(IpnResult $result, array $liveQuery, string $scriptName, ?string $paymentPageUrl): ?string
    {
        if ($result->kind !== IpnResult::KIND_RETURN || !$result->ok() || $result->invoiceId === null || $paymentPageUrl === null) {
            return null;
        }
        if (basename(str_replace('\\', '/', $scriptName)) !== 'ipn.php' || !isset($liveQuery['redirect'], $liveQuery['invoice_hash'])) {
            return null;
        }
        // Only a same-site absolute or root-relative page link, never one another host could inject.
        if (preg_match('#^(https?://[^/\s"<>\\\\]+)?/(?![/\\\\])[^\s"<>\\\\]*$#iD', $paymentPageUrl) !== 1) {
            return null;
        }

        return CheckoutFlow::returnUrl($paymentPageUrl);
    }
}
