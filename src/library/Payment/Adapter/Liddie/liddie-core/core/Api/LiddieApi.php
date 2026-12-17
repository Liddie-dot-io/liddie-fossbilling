<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api;

/**
 * The calls the core makes to Liddie. SdkLiddieApi implements it over the official
 * PHP SDK; tests use hand-written fakes (including lying ones).
 *
 * Every method throws ApiFailure and nothing else.
 */
interface LiddieApi
{
    /**
     * @param string $amount Fiat amount, plain decimal string.
     * @param array<string, mixed> $options SDK createPayment options (snake_case), including idempotency_key.
     * @return array<string, mixed> The API body plus `checkoutUrl` (full hosted checkout link or null).
     */
    public function createPayment(string $amount, array $options): array;

    /** @return array<string, mixed> Fresh payment detail (the source of truth). */
    public function getPayment(string $paymentId): array;

    /** @return array<string, mixed> */
    public function cancelPayment(string $paymentId): array;

    /**
     * The minimum order in USD, read from the public minimums endpoint: for $currency
     * (a Liddie ticker), or the LOWEST minimum across every currency when $currency is
     * null (the payer chooses on the hosted checkout). Null when the answer carries no
     * usable minimum. The value is advisory: it only explains a refusal to the payer, it
     * never decides anything about money.
     *
     * @return string|null Plain decimal string ("25").
     */
    public function minimumOrderUsd(?string $currency): ?string;

    /** Cheapest authenticated read, for the connection test. */
    public function probe(): void;

    /** Full hosted checkout link for a relative invoiceUrl, or null if it is not a safe same-origin path. */
    public function checkoutUrl(mixed $invoiceUrl): ?string;
}
