<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

final class RecordingLogger implements Logger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $lines = [];

    public function log(string $level, string $message, array $context = []): void
    {
        $this->lines[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    public function dump(): string
    {
        return json_encode($this->lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
