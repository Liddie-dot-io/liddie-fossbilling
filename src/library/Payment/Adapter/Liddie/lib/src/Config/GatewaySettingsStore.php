<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Config;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;

/**
 * The core's settings for one request: the gateway configuration, the store id and, at
 * checkout, the coin the payer picked. FOSSBilling saves the configuration through its own
 * gateway form, so save() is not used.
 */
final class GatewaySettingsStore implements SettingsStore
{
    public function __construct(
        private readonly GatewayConfig $config,
        private readonly StoreIdentity $identity,
        private readonly ?string $payCurrency = null,
    ) {
    }

    public function load(): ?Settings
    {
        if (!$this->config->isComplete()) {
            return null;
        }

        return $this->config->toSettings($this->identity->storeId(), $this->payCurrency);
    }

    public function save(Settings $settings): void
    {
        throw new \LogicException('Liddie settings are saved through the FOSSBilling payment gateway form');
    }
}
