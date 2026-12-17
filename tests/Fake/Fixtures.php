<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentBinding;

/**
 * Shared test data. The key and secret are obviously fake values with the real shapes, so
 * the redaction tests can look for them in logs and output.
 */
final class Fixtures
{
    public const API_KEY = 'lid_test_FAKEfakeFAKEfake0123456789abcdef';
    public const LIVE_KEY = 'lid_live_FAKEfakeFAKEfake0123456789abcdef';
    public const SECRET = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';
    public const STORE = 'st-0123456789abcdef01234567';
    public const OTHER_STORE = 'st-fedcba9876543210fedcba98';
    public const PAYMENT = '6a0000000000000000000001';
    public const PAYMENT_2 = '6a0000000000000000000002';
    public const INVOICE = 7;
    public const GATEWAY = 3;

    /**
     * The adapter config as FOSSBilling passes it (pay_gateway.config + test_mode + gateway_id).
     *
     * @param list<string> $coins
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function config(array $coins = ['LTC'], array $override = []): array
    {
        return array_merge([
            'test_api_key' => self::API_KEY,
            'test_webhook_secret' => self::SECRET,
            'api_key' => '',
            'webhook_secret' => '',
            'pay_currencies' => $coins,
            'expires_in_minutes' => '',
            'test_mode' => true,
            'gateway_id' => self::GATEWAY,
        ], $override);
    }

    public static function hashOf(int $invoiceId): string
    {
        return hash('sha256', 'invoice-' . $invoiceId);
    }

    /**
     * A payment read back from Liddie, bound to invoice 7 (reference fb-7, 49.90 USD).
     *
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function payment(string $status = 'FINISHED', array $override = [], string $paymentId = self::PAYMENT): array
    {
        return array_merge([
            '_id' => $paymentId,
            'status' => $status,
            'currency' => 'LTC',
            'amount' => 0.5,
            'amountExact' => '0.5',
            'amountPaid' => 0.5,
            'amountPaidExact' => '0.5',
            'fiatAmount' => 49.9,
            'fiatCurrency' => 'USD',
            'merchantOrderId' => 'fb-' . self::INVOICE,
            'invoiceUrl' => '/invoice/abc123',
            'expiresAt' => '2026-12-16T13:00:00Z',
            'metadata' => [
                PaymentBinding::META_STORE => self::STORE,
                PaymentBinding::META_ORDER => (string) self::INVOICE,
                PaymentBinding::META_PLATFORM => 'fossbilling',
            ],
        ], $override);
    }

    /**
     * @param array<string, mixed> $payment
     * @return array{0: int, 1: string}
     */
    public static function ok(array $payment, int $status = 200): array
    {
        return ScriptedTransport::json($status, $payment);
    }

    /** @return array{0: int, 1: string} */
    public static function minimum(string $currency, int|float $usd): array
    {
        return ScriptedTransport::json(200, ['ok' => true, 'data' => ['currency' => $currency, 'minAmountUsd' => $usd]]);
    }

    /**
     * A webhook signed exactly like Liddie: HMAC-SHA256(secret, "<timestamp>.<rawBody>").
     *
     * @param array<string, mixed> $override
     * @return array{0: string, 1: array<string, string>}
     */
    public static function webhook(int $timestamp, string $event = 'payment.finished', array $override = [], string $secret = self::SECRET, string $paymentId = self::PAYMENT): array
    {
        $payload = array_merge([
            'event' => $event,
            'paymentId' => $paymentId,
            'status' => 'FINISHED',
            'amountPaid' => 0.5,
            'underpaid' => false,
            'livemode' => false,
        ], $override);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return [$raw, [
            'x-liddie-sig' => hash_hmac('sha256', $timestamp . '.' . $raw, $secret),
            'x-liddie-timestamp' => (string) $timestamp,
            'x-liddie-event' => $event,
            'x-liddie-delivery-id' => 'dlv_1',
            'content-type' => 'application/json',
        ]];
    }

    /**
     * The request as FOSSBilling's ipn.php stores it for a webhook (headers in $_SERVER form).
     *
     * @param array{0: string, 1: array<string, string>} $webhook
     * @return array<string, mixed>
     */
    public static function ipnFromWebhook(array $webhook): array
    {
        [$raw, $headers] = $webhook;
        $server = ['REQUEST_METHOD' => 'POST'];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
        }

        return ['get' => ['gateway_id' => (string) self::GATEWAY], 'post' => [], 'server' => $server, 'http_raw_post_data' => $raw];
    }

    /**
     * The request ipn.php stores when the payer comes back from the hosted checkout.
     *
     * @return array<string, mixed>
     */
    public static function ipnFromReturn(string $invoiceId, string $hash): array
    {
        return [
            'get' => ['gateway_id' => (string) self::GATEWAY, 'invoice_id' => $invoiceId, 'invoice_hash' => $hash, 'redirect' => '1'],
            'post' => [],
            'server' => ['REQUEST_METHOD' => 'GET'],
            'http_raw_post_data' => '',
        ];
    }
}
