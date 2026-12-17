<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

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
 *   invoice). If the payer picks another coin and nothing was received yet, the unfunded
 *   payment is cancelled first and a new attempt is created.
 * - A refusal (for example a total below the minimum of the coin) is shown as a clear,
 *   safe message and the payer can pick another coin; the invoice stays unpaid.
 */
final class CheckoutFlow
{
    /** Open statuses in which nothing was received: the payment may be replaced. */
    private const UNFUNDED = ['AWAITING_CURRENCY', 'WAITING'];

    public function __construct(private readonly LiddieGateway $gateway)
    {
    }

    public function view(int $invoiceId, ?string $requestedCoin, CheckoutUrls $urls): CheckoutView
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

        try {
            if ($selected !== null && \count($coins) > 1) {
                $this->retireUnfundedPaymentInOtherCoin($invoiceId, $selected);
            }
            $result = $this->gateway->core($selected)->paymentCreator()->start((string) $invoiceId, $urls);
        } catch (PaymentCreationFailed $e) {
            return new CheckoutView(CheckoutView::REFUSED, $coins, $selected, Text::forCreationFailure($e), $e->reason === PaymentCreationFailed::BELOW_MINIMUM ? 'warning' : 'danger');
        } catch (ApiFailure $e) {
            $this->gateway->logger()->log('warning', 'Checkout: could not check the existing payment: ' . $e->getMessage(), ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);

            return new CheckoutView(CheckoutView::REFUSED, $coins, $selected, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'temporary')), 'danger');
        }

        if ($result->checkoutUrl !== null) {
            return new CheckoutView(CheckoutView::REDIRECT, $coins, $selected, null, null, $result->checkoutUrl, $result->reused);
        }
        $outcome = $result->settledOutcome ?? Outcome::Pending;
        $status = CustomerStatus::fromOutcome($outcome);

        return new CheckoutView(CheckoutView::STATUS, [], $selected, Text::forStatus($status), $outcome === Outcome::Fulfil ? 'success' : 'info');
    }

    /**
     * @throws ApiFailure
     */
    private function retireUnfundedPaymentInOtherCoin(int $invoiceId, string $coin): void
    {
        $order = $this->gateway->orders()->find((string) $invoiceId);
        $latest = $order?->latestPaymentId();
        if ($order === null || $latest === null || !$order->state->canBecomePaid()) {
            return;
        }
        $api = $this->gateway->api();
        $payment = $api->getPayment($latest);
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        $currency = \is_string($payment['currency'] ?? null) ? $payment['currency'] : null;
        if ($currency === null || $currency === $coin || !\in_array($status, self::UNFUNDED, true)) {
            return;
        }
        $api->cancelPayment($latest);
        $this->gateway->logger()->log('info', 'Checkout: the payer picked another currency; cancelled the unfunded payment', ['invoiceId' => $invoiceId, 'paymentId' => $latest]);
    }
}
