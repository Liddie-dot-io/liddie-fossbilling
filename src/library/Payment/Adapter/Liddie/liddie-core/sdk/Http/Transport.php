<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\Http;

/**
 * Sends one HTTP request. Implementations must not follow redirects.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string} HTTP status and raw response body.
     * @throws TransportException On a network failure or timeout.
     */
    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeoutSeconds): array;
}
