<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

/**
 * Whether an order total reaches the Liddie minimum for the payment method.
 *
 * The minimums are published in USD. A USD total is compared exactly. A EUR total is
 * compared through a deliberately wide exchange-rate band (1 EUR = 0.8 to 1.6 USD) so
 * the core never claims "below" or "met" on a guess: inside the band the answer is
 * Uncertain.
 */
final class MinimumCheck
{
    public const MET = 'met';
    public const BELOW = 'below';
    public const UNCERTAIN = 'uncertain';
    /** The minimum could not be read (network, edge, malformed answer). */
    public const UNKNOWN = 'unknown';

    /**
     * @param self::MET|self::BELOW|self::UNCERTAIN|self::UNKNOWN $status
     * @param string|null $minimumUsd The minimum in USD (plain decimal) when it could be read.
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $minimumUsd,
    ) {
    }

    /** True only when the total is certainly below the minimum. Use it to hide the payment method. */
    public function isBelow(): bool
    {
        return $this->status === self::BELOW;
    }
}
