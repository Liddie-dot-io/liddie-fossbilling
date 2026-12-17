<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

/**
 * The platform log sink (WooCommerce WC_Logger, PrestaShop PrestaShopLogger, ...).
 *
 * The core always hands the adapter's logger to RedactingLogger first, so an adapter
 * implementation only has to write the line; it must not add request bodies or headers.
 */
interface Logger
{
    /**
     * @param 'debug'|'info'|'warning'|'error'|'critical' $level
     * @param array<string, scalar|null> $context
     */
    public function log(string $level, string $message, array $context = []): void;
}
