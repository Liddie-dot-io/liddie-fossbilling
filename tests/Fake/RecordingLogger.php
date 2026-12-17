<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

final class RecordingLogger implements Logger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $lines = [];

    /**
     * Called after each line is recorded (level, message), so a test can make something happen
     * at a logged step of one request: a fresher read of the payment arriving right after the
     * core's own read, for example.
     *
     * @var (\Closure(string, string): void)|null
     */
    public ?\Closure $onLog = null;

    public function log(string $level, string $message, array $context = []): void
    {
        $this->lines[] = ['level' => $level, 'message' => $message, 'context' => $context];
        if ($this->onLog !== null) {
            ($this->onLog)($level, $message);
        }
    }

    public function dump(): string
    {
        return json_encode($this->lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
