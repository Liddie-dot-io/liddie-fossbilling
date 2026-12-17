<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

final class ReconcileReport
{
    public function __construct(
        public readonly int $ordersChecked,
        public readonly int $ordersMarkedPaid,
        public readonly int $ordersHeld,
        public readonly int $failures,
        /** Set when the run stopped early (rate limited, edge challenge, not configured). */
        public readonly ?string $stoppedReason = null,
    ) {
    }
}
