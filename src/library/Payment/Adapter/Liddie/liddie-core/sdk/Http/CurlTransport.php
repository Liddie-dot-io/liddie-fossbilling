<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\Http;

/**
 * cURL transport: HTTPS only, TLS verified, no redirects, hard timeouts.
 */
final class CurlTransport implements Transport
{
    /**
     * @param bool $httpsOnly Keep true in production. Tests against a local server set it to false.
     */
    public function __construct(private readonly bool $httpsOnly = true)
    {
        if (!\function_exists('curl_init')) {
            throw new \LogicException('The curl extension is required');
        }
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeoutSeconds): array
    {
        if ($method === '' || $url === '') {
            throw new TransportException('Method and URL are required');
        }
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('Could not initialise cURL');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $protocols = $this->httpsOnly ? CURLPROTO_HTTPS : (CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $timeoutMs = max(1, (int) round($timeoutSeconds * 1000));

        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 10_000),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);

        if ($response === false || $errno !== 0) {
            // The cURL error text can include the URL but never the headers; keep it generic anyway.
            throw new TransportException($errno === CURLE_OPERATION_TIMEDOUT ? 'Request timed out' : 'Network error (cURL ' . $errno . ')');
        }

        return [$status, (string) $response];
    }
}
