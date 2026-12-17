<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Log;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

/**
 * Wraps the platform logger and removes anything that looks like a secret before the
 * line is written: Liddie API keys, Bearer tokens, 64-hex webhook secrets and
 * signatures, and values of context keys whose name says they are secret.
 */
final class RedactingLogger implements Logger
{
    private const PATTERNS = [
        '/lid_(?:test|live)_[A-Za-z0-9_-]+/' => 'lid_***',
        '/Bearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer ***',
        '/\b[0-9a-fA-F]{64,}\b/' => '<hex-redacted>',
    ];

    private const SECRET_KEY = '/(key|secret|token|password|signature|sig|authorization|cookie)/i';

    /** Keys whose name contains "key" but carry no secret. */
    private const SAFE_KEYS = ['dedupeKey', 'orderKey'];

    public function __construct(private readonly Logger $inner)
    {
    }

    public static function wrap(Logger $logger): self
    {
        return $logger instanceof self ? $logger : new self($logger);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $clean = [];
        foreach ($context as $key => $value) {
            if (preg_match(self::SECRET_KEY, $key) === 1 && !\in_array($key, self::SAFE_KEYS, true)) {
                $clean[$key] = '<redacted>';
                continue;
            }
            $clean[$key] = \is_string($value) ? self::scrub($value) : $value;
        }
        $this->inner->log($level, self::scrub($message), $clean);
    }

    public static function scrub(string $text): string
    {
        $text = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? '<unloggable>';

        // Control characters would let a crafted value forge extra log lines.
        return preg_replace('/[\x00-\x08\x0a-\x1f\x7f]/', ' ', $text) ?? '<unloggable>';
    }
}
