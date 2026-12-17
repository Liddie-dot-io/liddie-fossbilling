<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;

final class ApplyResult
{
    public function __construct(
        public readonly Decision $decision,
        /** True when this call moved the order to Paid. */
        public readonly bool $markedPaid,
        /** True when this call moved the order to OnHold. */
        public readonly bool $heldForReview,
    ) {
    }
}
