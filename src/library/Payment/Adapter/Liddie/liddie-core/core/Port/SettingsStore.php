<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;

/**
 * Server-side settings storage. The API key and webhook secret are read here and
 * nowhere else; they are never rendered into a page or sent to the browser.
 */
interface SettingsStore
{
    /** Current settings, or null while the plugin is not configured. */
    public function load(): ?Settings;

    /** Persist validated settings (the output of SettingsValidator). */
    public function save(Settings $settings): void;
}
