<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;

/**
 * What the adapter's webhook endpoint answers. A 2xx tells Liddie the delivery is
 * handled; anything else makes Liddie retry it later. The body is a short JSON object
 * with no secrets and no internal error text.
 */
final class WebhookResponse
{
    public const ACCEPTED = 'accepted';
    public const IGNORED = 'ignored';
    public const REJECTED = 'rejected';
    public const RETRY = 'retry';
    public const DUPLICATE = 'duplicate';

    private function __construct(
        public readonly int $httpStatus,
        public readonly string $result,
        public readonly ?Outcome $outcome = null,
    ) {
    }

    public static function accepted(Outcome $outcome): self
    {
        return new self(200, self::ACCEPTED, $outcome);
    }

    /** Verified, but not for an order of this store (or nothing to do): acknowledge so Liddie stops retrying. */
    public static function ignored(): self
    {
        return new self(200, self::IGNORED);
    }

    /** An exact replay of a signed delivery that was already handled: acknowledged, nothing re-read. */
    public static function duplicate(): self
    {
        return new self(200, self::DUPLICATE);
    }

    /** Signature, timestamp or body refused. */
    public static function rejected(): self
    {
        return new self(401, self::REJECTED);
    }

    /** Temporary problem (Liddie unreachable, database down, final event not yet visible): Liddie retries. */
    public static function retry(): self
    {
        return new self(503, self::RETRY);
    }

    /** Not configured: answered with 503 so the delivery is kept and retried once the merchant finishes setup. */
    public static function notConfigured(): self
    {
        return new self(503, self::RETRY);
    }

    public function body(): string
    {
        return json_encode(['ok' => $this->httpStatus >= 200 && $this->httpStatus < 300, 'result' => $this->result], JSON_THROW_ON_ERROR);
    }
}
