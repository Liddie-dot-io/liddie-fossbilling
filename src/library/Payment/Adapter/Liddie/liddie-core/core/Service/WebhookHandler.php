<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\Fulfillment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\ProcessedEvents;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;
use LiddieFOSSBilling\Vendor\Liddie\Webhook;

/**
 * Raw body + headers -> verify -> read the payment back -> bind it to the order ->
 * decide -> apply once.
 *
 * The webhook is a notification, never proof. Its signature only gets it through the
 * door; the order is located from the payment READ BACK with the merchant key (its
 * metadata names this store and the order), and the decision combines the signed
 * payload with that read-back.
 */
final class WebhookHandler
{
    /** Statuses in which money has arrived and settlement is under way. */
    private const MONEY_MOVING_STATUSES = ['CONFIRMING', 'CONFIRMED', 'PARTIALLY_PAID', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING'];

    /**
     * @param \Closure(Settings): LiddieApi $apiFor
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly OrderStore $orders,
        private readonly \Closure $apiFor,
        private readonly SettlementApplier $applier,
        private readonly Logger $logger,
        private readonly Clock $clock,
        /** Remembers signed deliveries already handled, so an exact replay costs no read-back. Optional for older adapters. */
        private readonly ?ProcessedEvents $deliveries = null,
    ) {
    }

    /**
     * @param string $rawBody The exact request bytes, never a re-encoded array.
     * @param array<string, string|list<string>> $headers Request headers, any case.
     */
    public function handle(string $rawBody, array $headers): WebhookResponse
    {
        try {
            return $this->process($rawBody, $headers);
        } catch (ApiFailure $e) {
            $this->logger->log('warning', 'Webhook: Liddie read-back failed, asking Liddie to retry: ' . $e->getMessage(), ['kind' => $e->kind->value, 'httpStatus' => $e->httpStatus]);

            return WebhookResponse::retry();
        } catch (\Throwable $e) {
            // Store or platform failure: logged with its class only (messages can carry SQL or paths), retried by Liddie.
            $this->logger->log('error', 'Webhook: processing failed, asking Liddie to retry', ['exception' => $e::class]);

            return WebhookResponse::retry();
        }
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws ApiFailure
     */
    private function process(string $rawBody, array $headers): WebhookResponse
    {
        $settings = $this->settings->load();
        if ($settings === null || $settings->webhookSecret() === '') {
            $this->logger->log('error', 'Webhook received but the webhook signing secret is not configured');

            return WebhookResponse::notConfigured();
        }

        $verified = Webhook::verify($rawBody, $headers, $settings->webhookSecret(), $this->clock->now()->getTimestamp());
        if (!$verified->ok) {
            $this->logger->log('warning', 'Webhook rejected: ' . $verified->reason);

            return WebhookResponse::rejected();
        }
        $payload = $verified->payload;
        $paymentId = $payload['paymentId'] ?? null;
        if (!\is_string($paymentId) || preg_match('/^[0-9a-fA-F]{24}$/D', $paymentId) !== 1) {
            $this->logger->log('warning', 'Webhook ignored: the signed body has no valid payment id', ['event' => $verified->event]);

            return WebhookResponse::ignored();
        }
        $context = ['paymentId' => $paymentId, 'event' => $verified->event, 'dedupeKey' => $verified->dedupeKey];

        // An exact replay (same signed bytes, inside the timestamp window) was already handled:
        // answer it without another authenticated read-back, which would spend the merchant's
        // shared rate limit. A delivery that ended in a retry is forgotten, so its retry runs.
        // Money state never depends on this set: markPaid() stays the compare-and-set.
        $replayKey = 'delivery:' . hash('sha256', self::header($headers, 'x-liddie-timestamp') . '.' . $rawBody);
        if ($this->deliveries !== null && !$this->deliveries->remember($replayKey)) {
            $this->logger->log('info', 'Webhook: exact replay of a delivery already handled; acknowledged without a read-back', $context);

            return WebhookResponse::duplicate();
        }
        try {
            $response = $this->settle($payload, $paymentId, $verified->event, $settings, $context);
        } catch (\Throwable $e) {
            $this->deliveries?->forget($replayKey);
            throw $e;
        }
        if ($response->httpStatus >= 300) {
            $this->deliveries?->forget($replayKey);
        }

        return $response;
    }

    /**
     * Environment check, read-back, binding, decision and apply for a verified delivery.
     *
     * @param array<string, mixed> $payload
     * @param array<string, bool|float|int|string|null> $context
     * @throws ApiFailure
     */
    private function settle(array $payload, string $paymentId, string $event, Settings $settings, array $context): WebhookResponse
    {

        // A sandbox delivery is marked livemode:false; production deliveries carry no marker.
        $sandboxDelivery = ($payload['livemode'] ?? null) === false;
        if ($sandboxDelivery !== ($settings->environment === Environment::Sandbox)) {
            $this->logger->log('warning', 'Webhook ignored: delivery environment does not match the plugin environment', $context);

            return WebhookResponse::ignored();
        }

        $api = ($this->apiFor)($settings);
        try {
            $payment = $api->getPayment($paymentId);
        } catch (ApiFailure $e) {
            if ($e->kind === ApiFailureKind::NotFound) {
                $this->logger->log('warning', 'Webhook ignored: Liddie does not know this payment for this account', $context);

                return WebhookResponse::ignored();
            }
            throw $e;
        }

        $orderId = self::orderOfThisStore($payment, $settings);
        if ($orderId === null) {
            $orderId = $this->orderOfParent($api, $payment, $settings);
        }
        if ($orderId === null) {
            $this->flagOwnPaymentOfAnotherStoreId($payment, $paymentId, $context);
            $this->logger->log('info', 'Webhook ignored: the payment was not created by this store', $context);

            return WebhookResponse::ignored();
        }
        $order = $this->orders->find($orderId);
        if ($order === null) {
            $this->logger->log('error', 'Webhook: the payment names an order of this store that no longer exists; review the payment in the Liddie dashboard', $context + ['orderId' => $orderId]);

            return WebhookResponse::ignored();
        }

        $mismatch = PaymentBinding::mismatch($order, $paymentId, $payment, $settings->storeId);
        $decision = $mismatch !== null
            ? self::mismatchDecision($mismatch, $payment)
            : ReadBackDecision::decideWithWebhook($payload, $payment);

        if ($decision->outcome === Outcome::Pending && $event === Fulfillment::FINAL_EVENT) {
            if (\in_array($payment['status'] ?? null, self::MONEY_MOVING_STATUSES, true)) {
                // payment.finished is sent once and settlement is visibly under way: make Liddie retry.
                $this->logger->log('info', 'Webhook: final event received before the read-back shows settlement; asking Liddie to retry', $context);

                return WebhookResponse::retry();
            }
            // The read-back shows nothing received: the notification is wrong or forged. Acknowledge it
            // without effect; the return page and the reconcile keep reading the payment, so nothing is stranded.
            $this->logger->log('warning', 'Webhook: final event for a payment that Liddie reports as not received; acknowledged without effect', $context + ['orderId' => $order->id]);

            return WebhookResponse::accepted(Outcome::Pending);
        }

        $result = $this->applier->apply($order, $paymentId, $decision, $payment, ($payload['paymentId'] ?? null) === ($payment['_id'] ?? null) ? $payload : []);
        $this->logger->log('info', 'Webhook processed', $context + ['orderId' => $order->id, 'outcome' => $result->decision->outcome->value, 'markedPaid' => $result->markedPaid]);

        return WebhookResponse::accepted($result->decision->outcome);
    }

    /**
     * A payment whose metadata names another store id is never applied. When the order it
     * names nevertheless lists this exact payment id, the store id changed after the payment
     * was created (for example a reinstall): flag that order for review with a note instead
     * of ignoring the money silently. Nothing is paid; the binding still does not hold.
     *
     * @param array<string, mixed> $payment
     * @param array<string, bool|float|int|string|null> $context
     */
    private function flagOwnPaymentOfAnotherStoreId(array $payment, string $paymentId, array $context): void
    {
        $metadata = $payment['metadata'] ?? null;
        $orderId = \is_array($metadata) ? ($metadata[PaymentBinding::META_ORDER] ?? null) : null;
        if (!\is_string($orderId) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $orderId) !== 1) {
            return;
        }
        $order = $this->orders->find($orderId);
        if ($order === null || !$order->hasPayment($paymentId)) {
            return;
        }
        $this->logger->log('warning', 'Webhook: a payment of this order carries another store id; flagged for review', $context + ['orderId' => $orderId]);
        $this->orders->holdForReview($orderId);
        $this->applier->noteOnceFor($orderId, sprintf('store-id:%s', $paymentId), sprintf(
            'Liddie payment %s was created for this order under another store id (was the plugin reinstalled?), so it is not applied automatically. Check it in the Liddie dashboard, then fulfil or refund the order by hand.',
            $paymentId,
        ));
    }

    /**
     * One request header, matched case-insensitively ('' when absent).
     *
     * @param array<string, string|list<string>> $headers
     */
    private static function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return \is_array($value) ? ($value[0] ?? '') : $value;
            }
        }

        return '';
    }

    /**
     * The order id a payment's metadata names, when the metadata also names this store.
     *
     * @param array<string, mixed> $payment
     */
    private static function orderOfThisStore(array $payment, Settings $settings): ?string
    {
        $metadata = $payment['metadata'] ?? null;
        if (!\is_array($metadata) || ($metadata[PaymentBinding::META_STORE] ?? null) !== $settings->storeId) {
            return null;
        }
        $orderId = $metadata[PaymentBinding::META_ORDER] ?? null;

        return \is_string($orderId) && $orderId !== '' ? $orderId : null;
    }

    /**
     * A repeat deposit is a child payment that may not carry the parent's metadata. Its
     * order is found through the PARENT, read back with the merchant key; the child itself
     * is never attached to the order and never pays it (PaymentBinding sends it to review).
     *
     * @param array<string, mixed> $payment
     * @throws ApiFailure
     */
    private function orderOfParent(LiddieApi $api, array $payment, Settings $settings): ?string
    {
        $parentId = $payment['parentPaymentId'] ?? null;
        if (!\is_string($parentId) || preg_match('/^[0-9a-fA-F]{24}$/D', $parentId) !== 1 || $parentId === ($payment['_id'] ?? null)) {
            return null;
        }
        try {
            $parent = $api->getPayment($parentId);
        } catch (ApiFailure $e) {
            if ($e->kind === ApiFailureKind::NotFound) {
                return null;
            }
            throw $e;
        }
        if (($parent['_id'] ?? null) !== $parentId) {
            return null;
        }
        $orderId = self::orderOfThisStore($parent, $settings);
        if ($orderId === null) {
            return null;
        }
        $order = $this->orders->find($orderId);

        return $order !== null && $order->hasPayment($parentId) ? $orderId : null;
    }

    /**
     * A payment that is not bound to the order is never fulfilled. Money that has not
     * arrived yet needs no note; anything settled goes to review.
     *
     * @param array<string, mixed> $payment
     */
    private static function mismatchDecision(string $mismatch, array $payment): Decision
    {
        $readBack = ReadBackDecision::decide($payment);
        if ($readBack->outcome === Outcome::Pending && ($payment['status'] ?? null) !== 'PARTIALLY_PAID') {
            return $readBack;
        }
        if (($readBack->outcome === Outcome::Expired || $readBack->outcome === Outcome::Cancelled) && !self::showsMoney($payment)) {
            return $readBack;
        }

        return new Decision(Outcome::Review, $mismatch);
    }

    /** @param array<string, mixed> $payment */
    private static function showsMoney(array $payment): bool
    {
        return ReadBackDecision::largestReceived($payment) !== null;
    }
}
