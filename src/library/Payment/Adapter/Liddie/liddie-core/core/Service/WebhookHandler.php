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

        if ($decision->outcome === Outcome::Pending && $verified->event === Fulfillment::FINAL_EVENT) {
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

        $result = $this->applier->apply($order, $paymentId, $decision, $payment);
        $this->logger->log('info', 'Webhook processed', $context + ['orderId' => $order->id, 'outcome' => $decision->outcome->value, 'markedPaid' => $result->markedPaid]);

        return WebhookResponse::accepted($decision->outcome);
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
        if ($readBack->outcome === Outcome::Expired || $readBack->outcome === Outcome::Cancelled) {
            return $readBack;
        }

        return new Decision(Outcome::Review, $mismatch);
    }
}
