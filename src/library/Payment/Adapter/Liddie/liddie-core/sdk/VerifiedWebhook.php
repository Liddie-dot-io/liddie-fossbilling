<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie;

/**
 * Result of Webhook::verify(). When $ok is false, $reason says why.
 */
final class VerifiedWebhook
{
    /**
     * @param array<string, mixed> $payload
     */
    private function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        /** Event name, from the signed body. */
        public readonly string $event,
        /** The x-liddie-delivery-id header. It is NOT covered by the signature. */
        public readonly string $deliveryId,
        /** Deduplication key built only from signed fields (paymentId, event, amountPaid). Dedupe on this. */
        public readonly string $dedupeKey,
        public readonly array $payload,
    ) {
    }

    public static function rejected(string $reason): self
    {
        return new self(false, $reason, '', '', '', []);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function accepted(string $event, string $deliveryId, string $dedupeKey, array $payload): self
    {
        return new self(true, '', $event, $deliveryId, $dedupeKey, $payload);
    }
}
