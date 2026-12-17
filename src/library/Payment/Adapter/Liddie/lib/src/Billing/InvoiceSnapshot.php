<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Billing;

/**
 * What the adapter needs to know about a FOSSBilling invoice, read fresh from the database.
 */
final class InvoiceSnapshot
{
    public const UNPAID = 'unpaid';
    public const PAID = 'paid';
    public const REFUNDED = 'refunded';
    public const CANCELED = 'canceled';

    /**
     * @param string $total Total with tax as a plain decimal string with two decimals ("49.90").
     */
    public function __construct(
        public readonly int $id,
        public readonly string $hash,
        public readonly string $status,
        public readonly string $currency,
        public readonly string $total,
        public readonly int $clientId,
    ) {
    }

    public function isUnpaid(): bool
    {
        return $this->status === self::UNPAID;
    }
}
