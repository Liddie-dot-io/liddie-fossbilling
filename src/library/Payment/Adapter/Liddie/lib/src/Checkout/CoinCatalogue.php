<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

/**
 * The Liddie currencies a merchant can offer at checkout: ticker => display name, network
 * and icon (assets/coins). Names are proper nouns and are not translated.
 */
final class CoinCatalogue
{
    /** @var array<string, array{name: string, network: string, icon: string}> */
    public const COINS = [
        'BTC' => ['name' => 'Bitcoin', 'network' => 'Bitcoin', 'icon' => 'btc'],
        'LTC' => ['name' => 'Litecoin', 'network' => 'Litecoin', 'icon' => 'ltc'],
        'DOGE' => ['name' => 'Dogecoin', 'network' => 'Dogecoin', 'icon' => 'doge'],
        'DASH' => ['name' => 'Dash', 'network' => 'Dash', 'icon' => 'dash'],
        'BCH' => ['name' => 'Bitcoin Cash', 'network' => 'Bitcoin Cash', 'icon' => 'bch'],
        'ETH' => ['name' => 'Ethereum', 'network' => 'Ethereum', 'icon' => 'eth'],
        'ETH_BASE' => ['name' => 'Ethereum', 'network' => 'Base', 'icon' => 'eth'],
        'SOL' => ['name' => 'Solana', 'network' => 'Solana', 'icon' => 'sol'],
        'MATIC' => ['name' => 'Polygon', 'network' => 'Polygon', 'icon' => 'matic'],
        'BNB' => ['name' => 'BNB', 'network' => 'BNB Smart Chain', 'icon' => 'bnb'],
        'XRP' => ['name' => 'XRP', 'network' => 'XRP Ledger', 'icon' => 'xrp'],
        'AVAX' => ['name' => 'Avalanche', 'network' => 'Avalanche C-Chain', 'icon' => 'avax'],
        'TRX' => ['name' => 'TRON', 'network' => 'TRON', 'icon' => 'trx'],
        'USDT_TRC20' => ['name' => 'Tether USD', 'network' => 'TRON (TRC-20)', 'icon' => 'usdt'],
        'USDT_ERC20' => ['name' => 'Tether USD', 'network' => 'Ethereum (ERC-20)', 'icon' => 'usdt'],
        'USDT_POLYGON' => ['name' => 'Tether USD', 'network' => 'Polygon', 'icon' => 'usdt'],
        'USDT_BSC' => ['name' => 'Tether USD', 'network' => 'BNB Smart Chain', 'icon' => 'usdt'],
        'USDT_BASE' => ['name' => 'Tether USD', 'network' => 'Base', 'icon' => 'usdt'],
        'USDT_AVAX' => ['name' => 'Tether USD', 'network' => 'Avalanche C-Chain', 'icon' => 'usdt'],
        'USDC_ERC20' => ['name' => 'USD Coin', 'network' => 'Ethereum (ERC-20)', 'icon' => 'usdc'],
        'USDC_POLYGON' => ['name' => 'USD Coin', 'network' => 'Polygon', 'icon' => 'usdc'],
        'USDC_AVAX' => ['name' => 'USD Coin', 'network' => 'Avalanche C-Chain', 'icon' => 'usdc'],
        'USDC_SOL' => ['name' => 'USD Coin', 'network' => 'Solana', 'icon' => 'usdc'],
    ];

    public static function isKnown(string $ticker): bool
    {
        return isset(self::COINS[$ticker]);
    }

    /**
     * Ticker => "Name (network)" for the admin multiselect.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::COINS as $ticker => $coin) {
            $options[$ticker] = $coin['name'] === $coin['network'] ? $coin['name'] : $coin['name'] . ' (' . $coin['network'] . ')';
        }

        return $options;
    }

    /** Short symbol shown on the coin tile ("USDT", "ETH"). */
    /** "USDT (Tron)": the symbol with its network, for sentences; the bare ticker when unknown. */
    public static function label(string $ticker): string
    {
        $coin = self::COINS[$ticker] ?? null;

        return $coin === null ? $ticker : self::symbol($ticker) . ' (' . $coin['network'] . ')';
    }

    public static function symbol(string $ticker): string
    {
        return explode('_', $ticker)[0];
    }
}
