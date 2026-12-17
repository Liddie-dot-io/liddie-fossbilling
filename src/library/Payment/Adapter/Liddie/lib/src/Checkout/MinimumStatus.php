<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumCheck;

/**
 * Where an invoice total stands against the minimum payment of one coin.
 *
 * - BELOW: certainly below (the coin is disabled and no payment is requested).
 * - UNCERTAIN: a EUR total inside the exchange-rate band of a USD minimum (shown, not disabled).
 * - MET / UNKNOWN: nothing to show. An unknown minimum never disables anything.
 */
final class MinimumStatus
{
    /**
     * @param MinimumCheck::MET|MinimumCheck::BELOW|MinimumCheck::UNCERTAIN|MinimumCheck::UNKNOWN $status
     * @param CodedMinimum|null $minimum The figure to show (exact in the invoice currency when Liddie stated it, else the published USD figure).
     */
    public function __construct(
        public readonly string $status,
        public readonly ?CodedMinimum $minimum,
    ) {
    }

    public static function unknown(): self
    {
        return new self(MinimumCheck::UNKNOWN, null);
    }

    public function isBelow(): bool
    {
        return $this->status === MinimumCheck::BELOW;
    }

    /** Whether the minimum is worth showing next to the coin (below, or possibly below). */
    public function shows(): bool
    {
        return $this->minimum !== null && \in_array($this->status, [MinimumCheck::BELOW, MinimumCheck::UNCERTAIN], true);
    }
}
