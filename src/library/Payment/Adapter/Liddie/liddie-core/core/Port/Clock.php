<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

interface Clock
{
    public function now(): \DateTimeImmutable;

    /** Block for a bounded back-off. Tests use a fake that only records the call. */
    public function sleep(int $milliseconds): void;
}
