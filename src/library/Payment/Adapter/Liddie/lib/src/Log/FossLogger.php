<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Log;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

/**
 * Writes to FOSSBilling's logger on the "liddie" channel. The core wraps this in its
 * RedactingLogger first, so keys, secrets and signatures never reach it. The context is
 * appended as key=value pairs, and the message is passed as the only argument so the
 * FOSSBilling logger never runs it through sprintf.
 */
final class FossLogger implements Logger
{
    private const LEVELS = ['debug' => 'debug', 'info' => 'info', 'warning' => 'warning', 'error' => 'err', 'critical' => 'crit'];

    /** @param object $sink FOSSBilling's Box_Log (a dedicated clone, so its channel is not shared). */
    public function __construct(private readonly object $sink)
    {
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $line = 'Liddie: ' . $message;
        foreach ($context as $key => $value) {
            $line .= ' ' . $key . '=' . match (true) {
                $value === null => 'null',
                \is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };
        }
        $method = self::LEVELS[$level] ?? 'info';
        $callable = [$this->sink, $method];
        if (\is_callable($callable)) {
            $callable($line);
        }
    }
}
