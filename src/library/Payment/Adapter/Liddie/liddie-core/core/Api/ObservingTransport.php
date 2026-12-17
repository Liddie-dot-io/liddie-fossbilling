<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api;

use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;

/**
 * Decorates the SDK transport and remembers what the last request looked like, so a
 * failure can be classified precisely: was anything sent at all (a local validation
 * error is not a network error), and was a 403 an API answer (JSON) or an edge
 * challenge page (not JSON)? It never changes the request or the response.
 */
final class ObservingTransport implements Transport
{
    private int $requests = 0;
    private ?int $lastStatus = null;
    private bool $lastBodyIsJsonObject = false;
    private bool $lastFailedInTransport = false;

    public function __construct(private readonly Transport $inner)
    {
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeoutSeconds): array
    {
        $this->requests++;
        $this->lastStatus = null;
        $this->lastBodyIsJsonObject = false;
        $this->lastFailedInTransport = false;
        try {
            $response = $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
        } catch (TransportException $e) {
            $this->lastFailedInTransport = true;
            throw $e;
        }
        $this->lastStatus = $response[0];
        $this->lastBodyIsJsonObject = self::isJsonObject($response[1]);

        return $response;
    }

    public function reset(): void
    {
        $this->requests = 0;
        $this->lastStatus = null;
        $this->lastBodyIsJsonObject = false;
        $this->lastFailedInTransport = false;
    }

    public function requestCount(): int
    {
        return $this->requests;
    }

    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    public function lastBodyIsJsonObject(): bool
    {
        return $this->lastBodyIsJsonObject;
    }

    public function lastFailedInTransport(): bool
    {
        return $this->lastFailedInTransport;
    }

    private static function isJsonObject(string $raw): bool
    {
        if ($raw === '' || $raw[0] !== '{') {
            return false;
        }
        try {
            return \is_array(json_decode($raw, true, 64, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return false;
        }
    }
}
