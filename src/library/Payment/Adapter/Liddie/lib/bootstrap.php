<?php

declare(strict_types=1);

/*
 * Loads the Liddie FOSSBilling adapter classes (LiddieFOSSBilling\) and the scoped
 * Liddie core and SDK bundle (LiddieFOSSBilling\Vendor\). Safe to include more than once.
 *
 * Copyright 2026 Liddie. SPDX-License-Identifier: Apache-2.0
 */

if (!defined('LIDDIE_FOSSBILLING_BOOTSTRAPPED')) {
    define('LIDDIE_FOSSBILLING_BOOTSTRAPPED', true);

    require_once dirname(__DIR__) . '/liddie-core/autoload.php';

    spl_autoload_register(static function (string $class): void {
        $prefix = 'LiddieFOSSBilling\\';
        if (!str_starts_with($class, $prefix) || str_starts_with($class, $prefix . 'Vendor\\')) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        if (preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative) !== 1) {
            return;
        }
        $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}
