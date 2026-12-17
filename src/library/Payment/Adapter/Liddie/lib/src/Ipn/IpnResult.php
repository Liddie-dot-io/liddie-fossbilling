<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Ipn;

/**
 * What one request to FOSSBilling's ipn.php amounted to, for the transaction record and
 * the HTTP answer. `note` and `error` are merchant-facing English and never carry a key,
 * a secret or raw request data.
 */
final class IpnResult
{
    public const KIND_WEBHOOK = 'webhook';
    public const KIND_RETURN = 'return';
    public const KIND_UNKNOWN = 'unknown';

    private function __construct(
        public readonly string $kind,
        public readonly int $httpStatus,
        public readonly string $note,
        public readonly ?int $invoiceId,
        public readonly ?string $paymentId,
    ) {
    }

    public static function handled(string $kind, string $note, ?int $invoiceId, ?string $paymentId): self
    {
        return new self($kind, 200, $note, $invoiceId, $paymentId);
    }

    public static function failed(string $kind, int $httpStatus, string $note, ?int $invoiceId = null, ?string $paymentId = null): self
    {
        if ($httpStatus < 400 || $httpStatus > 599) {
            throw new \InvalidArgumentException('A failed IPN result needs a 4xx or 5xx status');
        }

        return new self($kind, $httpStatus, $note, $invoiceId, $paymentId);
    }

    public function ok(): bool
    {
        return $this->httpStatus >= 200 && $this->httpStatus < 300;
    }
}
