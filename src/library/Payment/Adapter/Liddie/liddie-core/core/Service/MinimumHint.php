<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

/**
 * What the checkout shows for one coin before the payer clicks: whether to disable it
 * and which minimum line to print under it.
 */
final class MinimumHint
{
    /**
     * @param MinimumCheck::MET|MinimumCheck::BELOW|MinimumCheck::UNCERTAIN|MinimumCheck::UNKNOWN $status
     * @param string|null $line The English source line from Terms::MINIMUM_LINE ("Minimum 23.00 EUR"), null when no figure is known.
     */
    public function __construct(
        public readonly ?string $ticker,
        public readonly string $status,
        public readonly ?string $amount,
        public readonly string $currency,
        public readonly ?string $line,
    ) {
    }

    /** Disable the coin: the total is certainly below its minimum. */
    public function isDisabled(): bool
    {
        return $this->status === MinimumCheck::BELOW;
    }

    /** Print the minimum line: the total is below or close to the minimum and a figure is known. */
    public function showsLine(): bool
    {
        return $this->line !== null && ($this->status === MinimumCheck::BELOW || $this->status === MinimumCheck::UNCERTAIN);
    }
}
