<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;

/**
 * The payer came back from the hosted checkout. The query string of the return URL is
 * never trusted: the adapter checks that the visitor owns the order (order key or a
 * signed token), then this handler reads the payments back and applies them exactly
 * like the webhook would.
 *
 * When Liddie cannot be read (or the plugin is not configured), the page shows the last
 * STORED state instead of a guess: the order's paid state, its review hold, and the last
 * confirmed state of its latest payment (PaymentSnapshots). A stored final state (Underpaid,
 * Under review, Expired, Cancelled) and a stored part payment (Partially paid) are shown as
 * such; any other open order reads Processing. Liddie answering that it does not know the
 * LATEST payment (NotFound) is a failed read too. That path never offers a payment step
 * (ReturnView::mayOfferPayment()) and its sentences never promise one (ReturnView::message()).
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

    /** The payer status alone (view()->status). */
    public function handle(string $orderId): CustomerStatus
    {
        return $this->view($orderId)->status;
    }

    /** The payer status, whether it comes from a failed read, and the last confirmed figures. */
    public function view(string $orderId): ReturnView
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return new ReturnView(CustomerStatus::Unknown, false, null);
        }
        if ($order->state === OrderState::Paid) {
            return new ReturnView(CustomerStatus::Paid, false, $this->lastConfirmed($order));
        }
        if ($order->paymentIds === [] || !$order->state->canBecomePaid()) {
            return new ReturnView(CustomerStatus::Unknown, false, $this->lastConfirmed($order));
        }
        $settings = $this->settings->load();
        if ($settings === null || $settings->apiKey() === '') {
            return $this->stored($order);
        }

        try {
            // The page speaks for the LATEST payment: Liddie not knowing it (NotFound) is a failed
            // read of it, never a live Processing or the status of an older attempt.
            $results = $this->synchronizer->sync(($this->apiFor)($settings), $order, $settings, true);
        } catch (ApiFailure $e) {
            // The webhook and the reconcile will settle it; meanwhile the stored state, not a guess.
            $this->logger->log('warning', 'Return page: could not read the payment back: ' . $e->getMessage(), ['orderId' => $orderId, 'kind' => $e->kind->value]);

            return $this->stored($order);
        }

        $latest = $results[0] ?? null;
        if ($latest === null) {
            // No read of the latest payment at all: a failed read, not a live status.
            $this->logger->log('warning', 'Return page: the latest payment was not read back', ['orderId' => $orderId]);

            return $this->stored($order);
        }
        $reloaded = $this->orders->find($orderId) ?? $order;
        if ($reloaded->state === OrderState::Paid) {
            return new ReturnView(CustomerStatus::Paid, false, $this->lastConfirmed($reloaded));
        }
        $status = CustomerStatus::fromOutcome($latest->decision->outcome, $latest->paymentStatus);

        return new ReturnView($status, false, $this->lastConfirmed($reloaded));
    }

    /**
     * The view after a failed read. A newer settled attempt applied before the failure still
     * pays the order (OrderSynchronizer), so the order is read again first.
     */
    private function stored(Order $order): ReturnView
    {
        $current = $this->orders->find($order->id) ?? $order;
        $snapshot = $this->lastConfirmed($current);
        if ($current->state === OrderState::Paid) {
            return new ReturnView(CustomerStatus::Paid, false, $snapshot);
        }

        return new ReturnView($this->storedStatus($current, $snapshot), true, $snapshot);
    }

    /**
     * The stored state as a payer status. Paid comes only from the order's own paid state
     * (handled before): a snapshot never claims it. A clean end the receipt markers contradict
     * reads Underpaid; one they cannot confirm (the marker store failed) reads Processing. A
     * stored part payment stays Partially paid (held or not): it is neither a review nor a
     * deposit being confirmed, and the page offers no payment step for it after a failed read.
     */
    private function storedStatus(Order $order, ?PaymentSnapshot $snapshot): CustomerStatus
    {
        $stored = $snapshot?->status;
        if ($order->state === OrderState::OnHold) {
            // The durable review hold: money waits for a person. Underpaid and an open part
            // payment keep their own word; any other hold is Under review.
            return \in_array($stored, [CustomerStatus::Underpaid, CustomerStatus::PartiallyPaid], true) ? $stored : CustomerStatus::UnderReview;
        }

        return match ($stored) {
            CustomerStatus::Underpaid, CustomerStatus::UnderReview, CustomerStatus::PartiallyPaid => $stored,
            CustomerStatus::Paid => CustomerStatus::UnderReview,
            CustomerStatus::Expired, CustomerStatus::Cancelled => match ($this->receivedForOrder($order)) {
                false => $stored,
                true => CustomerStatus::Underpaid,
                null => CustomerStatus::Processing,
            },
            default => CustomerStatus::Processing,
        };
    }

    /** Whether any read ever showed money for the order; null when the marker store cannot answer. */
    private function receivedForOrder(Order $order): ?bool
    {
        try {
            return $this->synchronizer->applier()->receivedForOrder($order);
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Return page: could not read the received-money markers: ' . $e::class, ['orderId' => $order->id]);

            return null;
        }
    }

    private function lastConfirmed(Order $order): ?PaymentSnapshot
    {
        return $this->synchronizer->applier()->snapshots()->forOrder($order);
    }
}
