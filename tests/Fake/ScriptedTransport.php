<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;

/**
 * Answers from a script, in order, and records every request, so the real SDK client runs
 * against edge challenges, dead networks and lying bodies.
 */
final class ScriptedTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /**
     * @param list<array{0: int, 1: string}|TransportException> $script
     */
    public function __construct(private array $script)
    {
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeoutSeconds): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $next = array_shift($this->script);
        if ($next === null) {
            throw new \LogicException('ScriptedTransport ran out of answers for ' . $method . ' ' . $url);
        }
        if ($next instanceof TransportException) {
            throw $next;
        }

        return $next;
    }

    public function remaining(): int
    {
        return \count($this->script);
    }

    /** @return array{0: int, 1: string} */
    public static function edgeChallenge(): array
    {
        return [403, '<!DOCTYPE html><html><head><title>Just a moment...</title></head><body>challenge</body></html>'];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: int, 1: string}
     */
    public static function json(int $status, array $body): array
    {
        return [$status, json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)];
    }
}
