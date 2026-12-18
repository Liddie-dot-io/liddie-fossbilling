<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;

/**
 * The payer came back from the hosted checkout. The query string of the return URL is
 * never trusted: the adapter checks that the visitor owns the order (order key or a
 * signed token), then this handler reads the payments back and applies them exactly
 * like the webhook would.
 */
final class ReturnHandler
{
    /**
     * @param \Closure(Settings): LiddieApi $apiFor
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly OrderStore $orders,
        private readonly \Closure $apiFor,
        private readonly OrderSynchronizer $synchronizer,
        private readonly Logger $logger,
    ) {
    }

    public function handle(string $orderId): CustomerStatus
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return CustomerStatus::Unknown;
        }
        if ($order->state === OrderState::Paid) {
            return CustomerStatus::Paid;
        }
        if ($order->paymentIds === [] || !$order->state->canBecomePaid()) {
            return CustomerStatus::Unknown;
        }
        $settings = $this->settings->load();
        if ($settings === null || $settings->apiKey() === '') {
            return CustomerStatus::Processing;
        }

        try {
            $results = $this->synchronizer->sync(($this->apiFor)($settings), $order, $settings);
        } catch (ApiFailure $e) {
            // The payer is told it is still being confirmed; the webhook and the reconcile will settle it.
            $this->logger->log('warning', 'Return page: could not read the payment back: ' . $e->getMessage(), ['orderId' => $orderId, 'kind' => $e->kind->value]);
            // A newer settled attempt is applied even when an older read fails.
            $reloaded = $this->orders->find($orderId);

            return $reloaded !== null && $reloaded->state === OrderState::Paid ? CustomerStatus::Paid : CustomerStatus::Processing;
        }

        $reloaded = $this->orders->find($orderId);
        if ($reloaded !== null && $reloaded->state === OrderState::Paid) {
            return CustomerStatus::Paid;
        }
        $latest = $results[0] ?? null;

        return $latest === null ? CustomerStatus::Processing : CustomerStatus::fromOutcome($latest->decision->outcome, $latest->paymentStatus);
    }
}
