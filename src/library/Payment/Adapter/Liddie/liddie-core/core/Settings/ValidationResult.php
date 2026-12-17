<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Settings;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;

final class ValidationResult
{
    /**
     * @param array<string, string> $errors field => merchant-facing English message (adapters may map the field to their own string)
     */
    public function __construct(
        public readonly ?Settings $settings,
        public readonly array $errors,
    ) {
    }

    public function isValid(): bool
    {
        return $this->settings !== null && $this->errors === [];
    }
}
