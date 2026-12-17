<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;

/**
 * Scheduled safety net (WP-Cron, PrestaShop/OpenCart cron, FOSSBilling cron): reads back
 * the payments of orders still awaiting payment, through the same path as the return
 * URL. Small batches, and it stops at the first rate limit or edge challenge so it never
 * competes with live checkouts for the merchant's request budget.
 */
final class Reconciler
{
    public const DEFAULT_BATCH = 10;
    /** Orders older than this are left to a person; Liddie invoices last at most 48 hours. */
    public const DEFAULT_LOOKBACK_DAYS = 14;

    /**
     * @param \Closure(Settings): LiddieApi $apiFor
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly OrderStore $orders,
        private readonly \Closure $apiFor,
        private readonly OrderSynchronizer $synchronizer,
        private readonly Logger $logger,
        private readonly Clock $clock,
    ) {
    }

    public function run(int $batch = self::DEFAULT_BATCH, int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS): ReconcileReport
    {
        if ($batch < 1 || $batch > 100 || $lookbackDays < 1 || $lookbackDays > 90) {
            throw new \InvalidArgumentException('batch must be 1-100 and lookbackDays 1-90');
        }
        $settings = $this->settings->load();
        if ($settings === null || !$settings->isReady()) {
            return new ReconcileReport(0, 0, 0, 0, 'not_configured');
        }
        try {
            $api = ($this->apiFor)($settings);
        } catch (ApiFailure $e) {
            $this->logger->log('error', 'Reconcile: ' . $e->getMessage(), ['kind' => $e->kind->value]);

            return new ReconcileReport(0, 0, 0, 1, $e->kind->value);
        }

        $orders = $this->orders->findAwaitingPayment($this->clock->now()->modify(sprintf('-%d days', $lookbackDays)), $batch);
        $checked = $paid = $held = $failures = 0;
        foreach ($orders as $order) {
            $checked++;
            try {
                foreach ($this->synchronizer->sync($api, $order, $settings) as $result) {
                    $paid += $result->markedPaid ? 1 : 0;
                    $held += $result->heldForReview ? 1 : 0;
                }
                $this->orders->markChecked($order->id, $this->clock->now());
            } catch (ApiFailure $e) {
                $failures++;
                $this->logger->log('warning', 'Reconcile: ' . $e->getMessage(), ['orderId' => $order->id, 'kind' => $e->kind->value]);
                if ($e->kind === ApiFailureKind::RateLimited || $e->kind === ApiFailureKind::EdgeChallenge || $e->kind->isConfiguration()) {
                    return new ReconcileReport($checked, $paid, $held, $failures, $e->kind->value);
                }
            } catch (\Throwable $e) {
                // One broken order (store error) must not stop the others; class only, messages can carry SQL.
                $failures++;
                $this->logger->log('error', 'Reconcile: processing an order failed', ['orderId' => $order->id, 'exception' => $e::class]);
            }
        }
        if ($paid > 0 || $held > 0) {
            $this->logger->log('info', 'Reconcile finished', ['checked' => $checked, 'markedPaid' => $paid, 'held' => $held, 'failures' => $failures]);
        }

        return new ReconcileReport($checked, $paid, $held, $failures);
    }
}
