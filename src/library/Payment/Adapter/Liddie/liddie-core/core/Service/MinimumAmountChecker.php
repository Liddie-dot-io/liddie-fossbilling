<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Compares an order total with the Liddie minimum order for the configured payment
 * currency (or the lowest minimum of all currencies when the payer chooses).
 *
 * Two uses:
 * - PaymentCreator calls it after Liddie refused a payment with a 400 that carries no
 *   error code, to tell a below-minimum total from any other refusal WITHOUT reading the
 *   error text.
 * - Adapters may call check() while rendering the checkout to hide the payment method for
 *   totals that are certainly below the minimum. It costs one public request, so cache the
 *   answer with the platform cache for a few minutes at most (minimums can change).
 */
final class MinimumAmountChecker
{
    /** 1 EUR is assumed to be worth between 0.8 and 1.6 USD (factors are tenths). */
    private const EUR_USD_LOW_TENTHS = 8;
    private const EUR_USD_HIGH_TENTHS = 16;

    /**
     * @param \Closure(Settings): LiddieApi $apiFor
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly \Closure $apiFor,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param string $fiatCurrency ISO 4217 code of the total (USD or EUR).
     * @param string $amount Plain decimal total.
     */
    public function check(string $fiatCurrency, string $amount): MinimumCheck
    {
        $settings = $this->settings->load();
        if ($settings === null || $settings->apiKey() === '') {
            return new MinimumCheck(MinimumCheck::UNKNOWN, null);
        }
        try {
            return $this->checkWith(($this->apiFor)($settings), $settings->payCurrency, $fiatCurrency, $amount);
        } catch (ApiFailure $e) {
            $this->logger->log('warning', 'Could not read the Liddie minimum order: ' . $e->getMessage(), ['kind' => $e->kind->value]);

            return new MinimumCheck(MinimumCheck::UNKNOWN, null);
        }
    }

    /**
     * @throws ApiFailure When the minimum cannot be read.
     */
    public function checkWith(LiddieApi $api, ?string $payCurrency, string $fiatCurrency, string $amount): MinimumCheck
    {
        if (!Decimal::isPlainDecimal($amount)) {
            return new MinimumCheck(MinimumCheck::UNKNOWN, null);
        }
        $minimum = $api->minimumOrderUsd($payCurrency);
        if ($minimum === null) {
            return new MinimumCheck(MinimumCheck::UNKNOWN, null);
        }

        return new MinimumCheck(self::compare(strtoupper($fiatCurrency), $amount, $minimum), $minimum);
    }

    /**
     * @return MinimumCheck::MET|MinimumCheck::BELOW|MinimumCheck::UNCERTAIN|MinimumCheck::UNKNOWN
     */
    public static function compare(string $fiatCurrency, string $amount, string $minimumUsd): string
    {
        if ($fiatCurrency === 'USD') {
            return Decimal::compare($amount, $minimumUsd) < 0 ? MinimumCheck::BELOW : MinimumCheck::MET;
        }
        if ($fiatCurrency !== 'EUR') {
            return MinimumCheck::UNKNOWN;
        }
        // amount x rate against minimum, with rate at both ends of the band, in tenths.
        $minimumTenths = Decimal::multiplyBy($minimumUsd, 10);
        if (Decimal::compare(Decimal::multiplyBy($amount, self::EUR_USD_HIGH_TENTHS), $minimumTenths) < 0) {
            return MinimumCheck::BELOW;
        }
        if (Decimal::compare(Decimal::multiplyBy($amount, self::EUR_USD_LOW_TENTHS), $minimumTenths) >= 0) {
            return MinimumCheck::MET;
        }

        return MinimumCheck::UNCERTAIN;
    }
}
