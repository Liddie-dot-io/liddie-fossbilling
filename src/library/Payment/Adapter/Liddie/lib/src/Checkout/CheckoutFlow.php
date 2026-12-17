<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Admin\StoreAlerts;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * The invoice payment step (FOSSBilling calls the adapter's getHtml()).
 *
 * - The merchant offers several coins: the payer picks one first (a GET form back to the
 *   same FOSSBilling payment page), then the payment is created for that coin.
 * - One coin, or none (the payer chooses on the Liddie checkout): the payment is created at once.
 * - A payment already started for the invoice is reused (idempotency key derived from the
 *   invoice). If the payer picks another coin while an unfunded payment is open, the page
 *   first asks to confirm (a deposit may already be on its way): only the confirm link,
 *   which carries a token bound to the invoice, the open payment and the new coin, cancels
 *   the open payment. A plain GET (a prefetcher, a forwarded link) never cancels anything.
 * - A refusal (for example a total below the minimum of the coin) is shown as a clear,
 *   safe message and the payer can pick another coin; the invoice stays unpaid. A refusal
 *   caused by the store's setup (display currency, key) is also recorded for the admin page.
 */
final class CheckoutFlow
{
    /** Open statuses in which nothing was received: the payment may be replaced. */
    private const UNFUNDED = ['AWAITING_CURRENCY', 'WAITING'];

    public function __construct(private readonly LiddieGateway $gateway)
    {
    }

    public function view(int $invoiceId, ?string $requestedCoin, CheckoutUrls $urls, ?string $switchToken = null): CheckoutView
    {
        $coins = $this->gateway->config()->payCurrencies;
        $selected = null;
        if (\count($coins) === 1) {
            $selected = $coins[0];
        } elseif ($requestedCoin !== null && \in_array($requestedCoin, $coins, true)) {
            $selected = $requestedCoin;
        }
        if (\count($coins) > 1 && $selected === null) {
            return new CheckoutView(CheckoutView::CHOOSE, $coins);
        }
        $invoice = $this->gateway->billing()->invoice($invoiceId);
        $invoiceCurrency = $invoice?->currency;

        try {
            if ($selected !== null && \count($coins) > 1 && $invoice !== null) {
                $open = $this->unfundedPaymentInOtherCoin($invoiceId, $selected);
                if ($open !== null) {
                    $expected = self::switchToken($invoice->hash, $invoiceId, $open['paymentId'], $selected);
                    if ($switchToken === null || !hash_equals($expected, $switchToken)) {
                        return new CheckoutView(CheckoutView::CONFIRM_SWITCH, $coins, $selected, Text::switchWarning($open['currency']), 'warning', null, false, null, $open['currency'], $expected);
                    }
                    $this->gateway->api()->cancelPayment($open['paymentId']);
                    $this->gateway->logger()->log('info', 'Checkout: the payer confirmed another currency; cancelled the unfunded payment', ['invoiceId' => $invoiceId, 'paymentId' => $open['paymentId']]);
                }
            }
            $result = $this->gateway->core($selected)->paymentCreator()->start((string) $invoiceId, $urls);
        } catch (PaymentCreationFailed $e) {
            if ($invoiceCurrency !== null) {
                $this->alerts()->recordCreationFailure($e, $invoiceId, $invoiceCurrency);
            }

            return new CheckoutView(CheckoutView::REFUSED, $coins, $selected, Text::forCreationFailure($e, $invoiceCurrency), $e->reason === PaymentCreationFailed::BELOW_MINIMUM ? 'warning' : 'danger', null, false, $e->reason);
        } catch (ApiFailure $e) {
            $this->gateway->logger()->log('warning', 'Checkout: could not check the existing payment: ' . $e->getMessage(), ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);

            return new CheckoutView(CheckoutView::REFUSED, $coins, $selected, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'temporary')), 'danger', null, false, PaymentCreationFailed::TEMPORARY);
        }

        if ($result->checkoutUrl !== null) {
            if (!$result->reused && $invoiceCurrency !== null) {
                $this->alerts()->recordCreated($invoiceCurrency);
            }

            // The core may keep the payer on a funded payment in another coin: show the coin really used.
            $used = $result->payCurrency !== null && \in_array($result->payCurrency, $coins, true) ? $result->payCurrency : $selected;

            return new CheckoutView(CheckoutView::REDIRECT, $coins, $used, null, null, $result->checkoutUrl, $result->reused);
        }
        $outcome = $result->settledOutcome ?? Outcome::Pending;
        $status = CustomerStatus::fromOutcome($outcome);

        return new CheckoutView(CheckoutView::STATUS, [], $selected, Text::forStatus($status), $outcome === Outcome::Fulfil ? 'success' : 'info');
    }

    /**
     * The confirm-switch token. Keyed with the invoice hash (the secret in the payer's link),
     * bound to the open payment and the new coin, so it cannot be guessed, reused for another
     * payment, or replayed after the switch.
     */
    public static function switchToken(string $invoiceHash, int $invoiceId, string $paymentId, string $coin): string
    {
        return substr(hash_hmac('sha256', implode("\x1f", ['liddie-switch', (string) $invoiceId, $paymentId, $coin]), $invoiceHash), 0, 32);
    }

    /**
     * The latest payment of the invoice when it is open, unfunded and in another coin.
     *
     * @return array{paymentId: string, currency: string}|null
     * @throws ApiFailure
     */
    private function unfundedPaymentInOtherCoin(int $invoiceId, string $coin): ?array
    {
        $order = $this->gateway->orders()->find((string) $invoiceId);
        $latest = $order?->latestPaymentId();
        if ($order === null || $latest === null || !$order->state->canBecomePaid()) {
            return null;
        }
        $payment = $this->gateway->api()->getPayment($latest);
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        $currency = \is_string($payment['currency'] ?? null) && preg_match('/^[A-Z0-9_]{2,20}$/D', $payment['currency']) === 1 ? $payment['currency'] : null;
        if ($currency === null || $currency === $coin || !\in_array($status, self::UNFUNDED, true)) {
            return null;
        }

        return ['paymentId' => $latest, 'currency' => $currency];
    }

    private function alerts(): StoreAlerts
    {
        return new StoreAlerts($this->gateway->database(), $this->gateway->clock());
    }
}
