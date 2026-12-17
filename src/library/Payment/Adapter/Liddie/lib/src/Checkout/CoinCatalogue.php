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
     * Ticker => description for the admin multiselect and summaries ("Tether USD (USDT) on Polygon").
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (array_keys(self::COINS) as $ticker) {
            $options[$ticker] = self::description($ticker);
        }

        return $options;
    }

    /**
     * The coin for sentences: its symbol, plus the network when the network is not the coin's
     * own chain ("LTC", "ETH on Base", "USDT on TRON (TRC-20)"). The bare ticker when unknown.
     */
    public static function label(string $ticker): string
    {
        $coin = self::COINS[$ticker] ?? null;

        return $coin === null ? $ticker : self::symbol($ticker) . (self::showsNetwork($ticker) ? ' on ' . $coin['network'] : '');
    }

    /**
     * The coin's full name with its symbol, plus the network when it adds information
     * ("Litecoin (LTC)", "Tether USD (USDT) on Polygon"). The bare ticker when unknown.
     */
    public static function description(string $ticker): string
    {
        $coin = self::COINS[$ticker] ?? null;

        return $coin === null ? $ticker : $coin['name'] . ' (' . self::symbol($ticker) . ')' . (self::showsNetwork($ticker) ? ' on ' . $coin['network'] : '');
    }

    /** Whether the network differs from the coin's own chain, so it is worth naming. */
    public static function showsNetwork(string $ticker): bool
    {
        $coin = self::COINS[$ticker] ?? null;

        return $coin !== null && $coin['network'] !== $coin['name'];
    }

    /** Short symbol shown on the coin tile ("USDT", "ETH"). */
    public static function symbol(string $ticker): string
    {
        return explode('_', $ticker)[0];
    }
}
