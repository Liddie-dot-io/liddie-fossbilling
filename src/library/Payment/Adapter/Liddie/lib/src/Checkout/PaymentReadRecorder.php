<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;

/**
 * Remembers the payments read back from Liddie during one request (GET
 * /api/v1/payments/<id> answered 200 with a JSON object), keyed by the id that was
 * requested, so the payment page can show the state of the payment the core just read on
 * the payer's return without reading it a second time. One return is one Liddie read.
 *
 * Display only: what is recorded is the same untrusted body the core received, and every
 * reader re-validates it (the id, the status, the coin, the amounts) exactly as it would
 * a read of its own. The latest read of an id wins (a later read is the fresher one); at
 * most MAX_PAYMENTS ids and MAX_BODY_BYTES per body are kept. It wraps the SDK transport
 * and never changes a request or a response.
 */
final class PaymentReadRecorder
{
    /** Payments kept at most (the core reads at most a few per invoice). */
    public const MAX_PAYMENTS = 16;

    /** A payment body larger than this is not kept (the reader then reads it itself). */
    public const MAX_BODY_BYTES = 262144;

    private const PAYMENT_PATH = '#/api/v1/payments/([0-9A-Za-z]{1,64})$#D';

    /** @var array<array-key, array<array-key, mixed>> Keyed by payment id (a numeric id becomes an int key). */
    private array $reads = [];

    public function reset(): void
    {
        $this->reads = [];
    }

    /**
     * The latest body read for $paymentId in this request, or null when it was not read.
     *
     * @return array<array-key, mixed>|null
     */
    public function payment(string $paymentId): ?array
    {
        return $this->reads[$paymentId] ?? null;
    }

    /**
     * @param \Closure(): Transport $inner
     * @return \Closure(): Transport
     */
    public function around(\Closure $inner): \Closure
    {
        return fn (): Transport => $this->wrap($inner());
    }

    public function wrap(Transport $inner): Transport
    {
        $recorder = $this;

        return new class ($inner, $recorder) implements Transport {
            public function __construct(private readonly Transport $inner, private readonly PaymentReadRecorder $recorder)
            {
            }

            public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeoutSeconds): array
            {
                $response = $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
                $this->recorder->observe($method, $url, $response[0], $response[1]);

                return $response;
            }
        };
    }

    /** @internal Called by the wrapping transport. */
    public function observe(string $method, string $url, int $status, string $raw): void
    {
        if ($method !== 'GET' || $status !== 200 || $raw === '' || $raw[0] !== '{' || \strlen($raw) > self::MAX_BODY_BYTES) {
            return;
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (!\is_string($path) || preg_match(self::PAYMENT_PATH, $path, $match) !== 1) {
            return;
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        if (!\is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            return;
        }
        $id = $match[1];
        unset($this->reads[$id]);
        if (\count($this->reads) >= self::MAX_PAYMENTS) {
            unset($this->reads[array_key_first($this->reads)]);
        }
        $this->reads[$id] = $decoded;
    }
}
