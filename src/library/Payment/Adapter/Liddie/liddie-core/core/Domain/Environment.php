<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

enum Environment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    public function keyPrefix(): string
    {
        return match ($this) {
            self::Sandbox => 'lid_test_',
            self::Production => 'lid_live_',
        };
    }

    public function other(): self
    {
        return $this === self::Sandbox ? self::Production : self::Sandbox;
    }
}
