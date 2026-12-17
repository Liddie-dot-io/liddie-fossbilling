<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api;

use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\LiddieException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\PluginCore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * LiddieApi over the official SDK. Adds two things the SDK leaves to the caller:
 * - classification of every failure into an ApiFailureKind, using the observing
 *   transport to tell an edge challenge (403, not JSON) from an API 403 (JSON);
 * - a bounded retry of edge challenges (the SDK already retries 429 and 5xx), with a
 *   growing pause. Requests are never altered to get past the edge: the same honest
 *   request is simply tried again later.
 */
final class SdkLiddieApi implements LiddieApi
{
    /** Pauses before the 2nd and 3rd attempt after an edge challenge. */
    private const EDGE_BACKOFF_MS = [1500, 4000];

    public function __construct(
        private readonly LiddieClient $client,
        private readonly ObservingTransport $transport,
        private readonly Clock $clock,
        private readonly Environment $environment,
        private readonly float $timeoutSeconds = 15.0,
        private readonly int $maxEdgeRetries = 2,
    ) {
        if ($maxEdgeRetries < 0 || $maxEdgeRetries > \count(self::EDGE_BACKOFF_MS)) {
            throw new \InvalidArgumentException('maxEdgeRetries must be between 0 and 2');
        }
    }

    public function createPayment(string $amount, array $options): array
    {
        if (!isset($options['idempotency_key'])) {
            // Retrying a creation is only safe with a caller-chosen, stable key.
            throw new ApiFailure(ApiFailureKind::LocalValidation, 'createPayment needs an idempotency_key');
        }

        return $this->call(fn (): array => $this->client->createPayment($amount, $options));
    }

    public function getPayment(string $paymentId): array
    {
        $payment = $this->call(fn (): array => $this->client->getPayment($paymentId));
        if ($payment === []) {
            throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'Liddie answered the payment read with an empty body');
        }

        return $payment;
    }

    public function cancelPayment(string $paymentId): array
    {
        return $this->call(fn (): array => $this->client->cancelPayment($paymentId));
    }

    public function minimumOrderUsd(?string $currency): ?string
    {
        if ($currency !== null && preg_match('/^[A-Z0-9_]{2,20}$/D', $currency) !== 1) {
            throw new ApiFailure(ApiFailureKind::LocalValidation, 'The currency must be an upper-case Liddie ticker');
        }
        $body = $this->call(fn (): array => $this->publicGet('/api/v1/min-orders' . ($currency === null ? '' : '/' . $currency)));
        $data = $body['data'] ?? null;
        if (!\is_array($data)) {
            return null;
        }
        if ($currency !== null) {
            // The single-currency variant answers a bare object; it must name the currency asked for.
            return ($data['currency'] ?? null) === $currency ? self::positiveUsd($data['minAmountUsd'] ?? null) : null;
        }
        $lowest = null;
        foreach ($data as $row) {
            $value = \is_array($row) ? self::positiveUsd($row['minAmountUsd'] ?? null) : null;
            if ($value !== null && ($lowest === null || Decimal::compare($value, $lowest) < 0)) {
                $lowest = $value;
            }
        }

        return $lowest;
    }

    public function probe(): void
    {
        $this->call(fn (): array => $this->client->listPayments(['limit' => 1]));
    }

    public function checkoutUrl(mixed $invoiceUrl): ?string
    {
        return $this->client->checkoutUrl($invoiceUrl);
    }

    /**
     * An unauthenticated GET of a public route: the API key is never sent where it is not
     * needed. Failures are raised as LiddieException so call() classifies them like SDK calls.
     *
     * @return array<string, mixed>
     */
    private function publicGet(string $path): array
    {
        $url = LiddieClient::ENVIRONMENTS[$this->environment->value]['apiBase'] . $path;
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'liddie-plugin-core/' . PluginCore::VERSION];
        try {
            [$status, $raw] = $this->transport->send('GET', $url, $headers, null, $this->timeoutSeconds);
        } catch (TransportException $e) {
            throw new LiddieException('Request to Liddie failed: ' . $e->getMessage());
        }
        try {
            $decoded = $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        $body = \is_array($decoded) ? $decoded : [];
        if ($status < 200 || $status >= 300) {
            $error = $body['error'] ?? null;
            $code = \is_array($error) && \is_string($error['code'] ?? null) ? $error['code'] : null;

            throw new LiddieException('HTTP ' . $status, $status, $code, $body);
        }
        if (!\is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'Liddie answered the minimums read with an unexpected body', $status);
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /** A finite, strictly positive USD figure as a plain decimal, or null for anything else. */
    private static function positiveUsd(mixed $value): ?string
    {
        $decimal = Decimal::fromJsonNumber($value);

        return $decimal !== null && Decimal::isPositive($decimal) ? $decimal : null;
    }

    /**
     * @param \Closure(): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function call(\Closure $operation): array
    {
        for ($attempt = 0; ; $attempt++) {
            $this->transport->reset();
            try {
                return $operation();
            } catch (LiddieException $e) {
                $failure = $this->classify($e);
                if ($failure->kind !== ApiFailureKind::EdgeChallenge || $attempt >= $this->maxEdgeRetries) {
                    throw $failure;
                }
                $this->clock->sleep(self::EDGE_BACKOFF_MS[$attempt]);
            }
        }
    }

    private function classify(LiddieException $e): ApiFailure
    {
        $status = $e->status;
        if ($status === null) {
            if ($this->transport->requestCount() === 0) {
                return new ApiFailure(ApiFailureKind::LocalValidation, 'The request was refused before sending: ' . $e->getMessage(), null, null, $e);
            }

            return new ApiFailure(ApiFailureKind::Network, 'Liddie could not be reached (network error or timeout)', null, null, $e);
        }
        $code = $e->errorCode;
        $apiAnswered = $this->transport->lastBodyIsJsonObject();
        $body = \is_array($e->body) ? $e->body : [];
        $details = \is_array($body['error'] ?? null) ? $body['error'] : [];

        return match (true) {
            $status === 401 => new ApiFailure(ApiFailureKind::BadKey, 'Liddie rejected the API key (HTTP 401)', $status, $code, $e),
            $status === 403 && !$apiAnswered => new ApiFailure(ApiFailureKind::EdgeChallenge, 'The request was challenged by the network edge in front of Liddie (HTTP 403, not an API answer); it will be retried later', $status, null, $e),
            $status === 403 => new ApiFailure(ApiFailureKind::Forbidden, 'Liddie refused the request (HTTP 403' . ($code !== null ? ', ' . $code : '') . '): check the key permissions, IP allowlist and account status', $status, $code, $e),
            $status === 404 => new ApiFailure(ApiFailureKind::NotFound, 'Liddie does not know this payment for this account (HTTP 404)', $status, $code, $e),
            $status === 409 => new ApiFailure(ApiFailureKind::Conflict, 'Liddie refused the request with a conflict (HTTP 409' . ($code !== null ? ', ' . $code : '') . ')', $status, $code, $e),
            $status === 429 => new ApiFailure(ApiFailureKind::RateLimited, 'Liddie rate limit reached (HTTP 429)', $status, $code, $e),
            $status >= 500 => new ApiFailure(ApiFailureKind::ServiceUnavailable, sprintf('Liddie is temporarily unavailable (HTTP %d)', $status), $status, $code, $e),
            $status >= 400 => new ApiFailure(ApiFailureKind::InvalidRequest, sprintf('Liddie refused the request as invalid (HTTP %d%s)', $status, $code !== null ? ', ' . $code : ''), $status, $code, $e, $details),
            default => new ApiFailure(ApiFailureKind::UnexpectedResponse, sprintf('Unexpected answer from Liddie (HTTP %d)', $status), $status, $code, $e),
        };
    }
}
