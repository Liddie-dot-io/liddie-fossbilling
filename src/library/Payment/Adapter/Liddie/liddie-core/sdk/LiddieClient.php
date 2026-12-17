<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie;

use LiddieFOSSBilling\Vendor\Liddie\Http\CurlTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\Internal\Json;

/**
 * Minimal client for the Liddie merchant API.
 *
 * Security choices:
 * - The API key is only ever sent to the fixed Liddie origin of the chosen environment.
 * - Redirects are refused, so the Authorization header can never be forwarded elsewhere.
 * - Every request has a timeout.
 * - The key is never included in errors, and is hidden from var_dump() and print_r().
 */
final class LiddieClient
{
    public const ENVIRONMENTS = [
        'sandbox' => ['apiBase' => 'https://sandbox.liddie.io', 'checkoutBase' => 'https://sandbox.liddie.io', 'keyPrefix' => 'lid_test_'],
        'production' => ['apiBase' => 'https://api.liddie.io', 'checkoutBase' => 'https://dash.liddie.io', 'keyPrefix' => 'lid_live_'],
    ];

    /** Statuses after which the payment has been settled to the merchant balance. */
    public const SETTLED_STATUSES = ['SWEPT', 'FINISHED'];

    /**
     * Statuses without a settlement. EXPIRED is not final: a late deposit to the same
     * address can still be detected and settled.
     */
    public const FAILED_STATUSES = ['EXPIRED', 'CANCELLED', 'FAILED'];

    private const RETRYABLE_STATUS = [429, 502, 503, 504];

    /** Optional create-payment fields, snake_case option => API field. */
    private const PAYMENT_FIELDS = [
        'currency' => 'currency',
        'fiat_currency' => 'fiatCurrency',
        'merchant_order_id' => 'merchantOrderId',
        'customer_id' => 'customerId',
        'extra_id' => 'extraId',
        'metadata' => 'metadata',
        'invoice_callback_url' => 'invoiceCallbackUrl',
        'invoice_cancel_url' => 'invoiceCancelUrl',
        'ipn_callback_url' => 'ipnCallbackUrl',
        'expires_in' => 'expiresIn',
    ];

    private const AMOUNT_PATTERN = '/^\d{1,12}(\.\d{1,8})?$/D';
    private const MAX_FIAT_AMOUNT = 999_999_999_999;
    /** A JSON number is a double: beyond 15 significant digits it no longer holds the exact decimal. */
    private const MAX_SIGNIFICANT_DIGITS = 15;
    private const MAX_RETRIES_LIMIT = 10;

    /**
     * API keys live outside the instance, so var_export(), (array) casts and
     * serialize() of a client never contain them.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $apiKeys = null;

    /** @var array{apiBase: string, checkoutBase: string, keyPrefix: string} */
    private readonly array $env;
    private readonly string $environment;
    private readonly Transport $transport;
    private readonly int $maxRetries;

    /**
     * @param string $apiKey Secret key: lid_test_... (sandbox) or lid_live_... (production).
     * @param string $environment 'sandbox' (default) or 'production'.
     * @param float $timeoutSeconds Per-request timeout.
     * @param int $maxRetries Retries on 429/502/503/504 and network errors, for reads and payment creation.
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        string $environment = 'sandbox',
        private readonly float $timeoutSeconds = 15.0,
        int $maxRetries = 2,
        ?Transport $transport = null,
    ) {
        $env = self::ENVIRONMENTS[$environment] ?? null;
        if ($env === null) {
            throw new LiddieException('Unknown environment (use "sandbox" or "production")');
        }
        if (!str_starts_with($apiKey, $env['keyPrefix'])) {
            throw new LiddieException(sprintf('The %s environment needs a secret key starting with %s', $environment, $env['keyPrefix']));
        }
        // Secret keys are lid_test_ / lid_live_ followed by base64url characters. A strict
        // check keeps control characters (which would break or leak through headers) out.
        if (preg_match('/^[A-Za-z0-9_-]{8,256}$/D', substr($apiKey, \strlen($env['keyPrefix']))) !== 1) {
            throw new LiddieException('The API key is malformed (check for spaces or hidden characters)');
        }
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0) {
            throw new LiddieException('timeoutSeconds must be a positive, finite number of seconds');
        }
        if ($maxRetries < 0 || $maxRetries > self::MAX_RETRIES_LIMIT) {
            throw new LiddieException(sprintf('maxRetries must be an integer from 0 to %d', self::MAX_RETRIES_LIMIT));
        }
        self::$apiKeys ??= new \WeakMap();
        self::$apiKeys[$this] = $apiKey;
        $this->env = $env;
        $this->environment = $environment;
        $this->maxRetries = $maxRetries;
        $this->transport = $transport ?? new CurlTransport();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['environment' => $this->environment, 'apiKey' => '<redacted>'];
    }

    public function __clone()
    {
        throw new \LogicException('A LiddieClient cannot be cloned; create a new one from your configuration');
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('A LiddieClient cannot be serialized; create a new one from your configuration');
    }

    /**
     * Create a payment. `$amount` is a FIAT amount in your display currency (USD or EUR).
     *
     * An Idempotency-Key is always sent; pass your own (for example the order id) in
     * `idempotency_key` so a retry after a crash never creates a second invoice. The
     * result has an extra `checkoutUrl` field with the full hosted checkout link.
     *
     * @param mixed $amount Fiat amount: an int, a float, or a plain decimal string such as "49.90"
     *     (up to 12 integer digits and 8 decimals).
     * @param array<string, mixed> $options currency, fiat_currency, merchant_order_id, customer_id, extra_id,
     *     metadata, invoice_callback_url, invoice_cancel_url, ipn_callback_url, expires_in, idempotency_key
     * @return array<string, mixed>
     */
    public function createPayment(mixed $amount, array $options = []): array
    {
        $idempotencyKey = $options['idempotency_key'] ?? bin2hex(random_bytes(16));
        if (!\is_string($idempotencyKey) || preg_match('/^[\x21-\x7e]{1,255}$/D', $idempotencyKey) !== 1) {
            throw new LiddieException('idempotency_key must be 1-255 printable ASCII characters without spaces');
        }
        $unknown = array_diff(array_keys($options), [...array_keys(self::PAYMENT_FIELDS), 'idempotency_key']);
        if ($unknown !== []) {
            throw new LiddieException('Unknown option: ' . implode(', ', $unknown));
        }

        $body = ['amount' => self::fiatAmount($amount)];
        foreach (self::PAYMENT_FIELDS as $option => $field) {
            if (isset($options[$option])) {
                $body[$field] = $options[$option];
            }
        }

        $payment = $this->request('POST', '/api/v1/payments', $body, ['Idempotency-Key' => $idempotencyKey], true);
        $payment['checkoutUrl'] = $this->checkoutUrl($payment['invoiceUrl'] ?? null);

        return $payment;
    }

    /**
     * Read one payment. This is the source of truth before fulfilling an order.
     *
     * @return array<string, mixed>
     */
    public function getPayment(string $paymentId): array
    {
        return $this->request('GET', '/api/v1/payments/' . self::assertPaymentId($paymentId), null, [], true);
    }

    /**
     * List payments: ['items' => [...], 'total' => n].
     *
     * @param array<string, scalar|null> $filters status, currency, from, to, q, page, limit
     * @return array<string, mixed>
     */
    public function listPayments(array $filters = []): array
    {
        $query = http_build_query(array_filter($filters, static fn ($v) => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

        return $this->request('GET', '/api/v1/payments' . ($query === '' ? '' : '?' . $query), null, [], true);
    }

    /**
     * Cancel a payment that has received nothing yet.
     *
     * @return array<string, mixed>
     */
    public function cancelPayment(string $paymentId): array
    {
        return $this->request('POST', '/api/v1/payments/' . self::assertPaymentId($paymentId) . '/cancel', new \stdClass());
    }

    /**
     * Sandbox only: simulate a deposit on one of your sandbox payments.
     *
     * @param string $scenario paid, partial, underpaid, overpaid, expire, cancel, wrong_currency,
     *     repeat_deposit or aml_flag
     * @param array{amount?: string, confirmations?: 'instant'|'stepped'} $options
     * @return array<string, mixed>
     */
    public function simulatePayment(string $paymentId, string $scenario, array $options = []): array
    {
        if ($this->environment !== 'sandbox') {
            throw new LiddieException('simulatePayment is only available in the sandbox');
        }
        $result = $this->request(
            'POST',
            '/api/v1/sandbox/payments/' . self::assertPaymentId($paymentId) . '/simulate',
            ['scenario' => $scenario] + array_intersect_key($options, ['amount' => true, 'confirmations' => true]),
        );

        return Json::isObject($result['data'] ?? null) ? $result['data'] : $result;
    }

    /** Turn the relative invoiceUrl returned by the API into the full hosted checkout link. */
    public function checkoutUrl(mixed $invoiceUrl): ?string
    {
        // Only a same-origin path: "//host" and backslashes would resolve to another origin.
        if (!\is_string($invoiceUrl) || preg_match('#^/(?![/\\\\])[^\\\\\x00-\x20\x7f]*$#D', $invoiceUrl) !== 1) {
            return null;
        }

        return $this->env['checkoutBase'] . $invoiceUrl;
    }

    /** Validate a payment id before it is placed in a URL path. */
    public static function assertPaymentId(mixed $paymentId): string
    {
        if (!\is_string($paymentId) || preg_match('/^[0-9a-fA-F]{24}$/D', $paymentId) !== 1) {
            throw new LiddieException('paymentId must be a 24-character hexadecimal id');
        }

        return $paymentId;
    }

    /**
     * Validate a fiat amount and return it as a JSON number. Numbers are checked through
     * their shortest decimal form, strings must be plain ASCII decimals, booleans are
     * refused even outside strict_types, and all are limited to 12 integer digits,
     * 8 decimals and 15 significant digits, so the amount sent is exactly the amount meant.
     */
    private static function fiatAmount(mixed $amount): int|float
    {
        $message = 'amount must be a positive fiat amount with at most 8 decimals and 15 significant digits, for example 49.90';
        $decimal = match (true) {
            \is_string($amount) => $amount,
            \is_int($amount) => (string) $amount,
            \is_float($amount) && is_finite($amount) => self::shortestDecimal($amount),
            default => throw new LiddieException($message),
        };
        if (preg_match(self::AMOUNT_PATTERN, $decimal) !== 1 || self::significantDigits($decimal) > self::MAX_SIGNIFICANT_DIGITS) {
            throw new LiddieException($message);
        }
        $value = str_contains($decimal, '.') ? (float) $decimal : (int) $decimal;
        if ($value <= 0 || $value > self::MAX_FIAT_AMOUNT) {
            throw new LiddieException($message);
        }

        return $value;
    }

    /** The shortest decimal that round-trips to the float, without depending on php.ini precision. */
    private static function shortestDecimal(float $value): string
    {
        for ($digits = 1; $digits <= 17; $digits++) {
            $candidate = sprintf('%.' . $digits . 'G', $value);
            if ((float) $candidate === $value) {
                break;
            }
        }
        $candidate = sprintf('%.' . $digits . 'G', $value);
        if (stripos($candidate, 'E') !== false) {
            return $candidate; // rejected by the pattern: far too small or too large for a fiat amount
        }

        return str_contains($candidate, '.') ? rtrim(rtrim($candidate, '0'), '.') : $candidate;
    }

    /** Significant digits of a plain decimal string ("0012.50" has 3). */
    private static function significantDigits(string $decimal): int
    {
        [$integer, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return \strlen(ltrim($integer . rtrim($fraction, '0'), '0'));
    }

    /**
     * @param array<string, mixed>|\stdClass|null $body
     * @param array<string, string> $extraHeaders
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array|\stdClass|null $body = null, array $extraHeaders = [], bool $retry = false): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . (self::$apiKeys[$this] ?? ''),
            'Accept' => 'application/json',
            'User-Agent' => 'liddie-php/0.1.0',
        ] + $extraHeaders;
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }

        $attempts = $retry ? $this->maxRetries + 1 : 1;
        $lastError = null;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if ($attempt > 0) {
                usleep((int) (min(8.0, 0.5 * 2 ** ($attempt - 1)) * 1_000_000) + random_int(0, 250_000));
            }
            try {
                [$status, $raw] = $this->transport->send($method, $this->env['apiBase'] . $path, $headers, $payload, $this->timeoutSeconds);
            } catch (TransportException $e) {
                $lastError = new LiddieException('Request to Liddie failed: ' . $e->getMessage());
                continue;
            }
            $parsed = self::parseJson($raw, $status);
            if ($status >= 200 && $status < 300) {
                return Json::isObject($parsed) ? $parsed : [];
            }
            $lastError = self::toError($status, $parsed);
            if (!\in_array($status, self::RETRYABLE_STATUS, true)) {
                break;
            }
        }

        throw $lastError ?? new LiddieException('Request to Liddie failed');
    }

    private static function parseJson(string $raw, int $status): mixed
    {
        if ($raw === '') {
            return [];
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['error' => sprintf('Unexpected non-JSON response (HTTP %d)', $status)];
        }
    }

    private static function toError(int $status, mixed $body): LiddieException
    {
        // The API uses two error shapes: {"error":"message"} and {"ok":false,"error":{"code","message"}}.
        $error = \is_array($body) ? ($body['error'] ?? null) : null;
        if (\is_array($error)) {
            $code = isset($error['code']) && \is_string($error['code']) ? $error['code'] : null;

            $message = isset($error['message']) && \is_string($error['message']) ? $error['message'] : 'HTTP ' . $status;

            return new LiddieException($message, $status, $code, $body);
        }

        return new LiddieException(\is_string($error) ? $error : 'HTTP ' . $status, $status, null, $body);
    }
}
