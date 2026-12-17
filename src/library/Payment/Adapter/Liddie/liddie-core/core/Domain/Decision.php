<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

/**
 * An outcome plus the merchant-facing reason (no secrets, no internal errors).
 */
final class Decision
{
    public function __construct(
        public readonly Outcome $outcome,
        public readonly string $reason = '',
    ) {
    }
}
