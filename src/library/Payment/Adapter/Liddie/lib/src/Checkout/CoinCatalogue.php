<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;

/**
 * The Liddie coins a merchant can offer, named by the core term table (I18n\Terms) in its
 * one format "SYMBOL (Network)" ("USDT (Tron)", "ETH (Base)"), with the core's icon set
 * (liddie-core/assets/coins). No coin name or icon is defined in this adapter. Names are
 * proper nouns and are not translated.
 */
final class CoinCatalogue
{
    public static function isKnown(string $ticker): bool
    {
        return Terms::isTicker($ticker);
    }

    /** @return list<string> Every Liddie ticker, in the order of the Liddie currency registry. */
    public static function tickers(): array
    {
        return Terms::tickers();
    }

    /**
     * Ticker => name for the admin multiselect and summaries ("USDT (Polygon)").
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (Terms::tickers() as $ticker) {
            $options[$ticker] = Terms::displayName($ticker);
        }

        return $options;
    }

    /** The coin's name for tiles and sentences: "USDT (Tron)", "LTC (Litecoin)"; the bare ticker when unknown. */
    public static function label(string $ticker): string
    {
        return Terms::displayName($ticker);
    }

    /**
     * The coin's full name under the tile name, when it adds information ("Tether USD" under
     * "USDT (Tron)"); null when it only repeats the symbol or the network ("LTC (Litecoin)").
     */
    public static function fullName(string $ticker): ?string
    {
        if (!Terms::isTicker($ticker)) {
            return null;
        }
        $name = Terms::coinName($ticker);

        return $name === Terms::symbol($ticker) || $name === Terms::network($ticker) ? null : $name;
    }

    /** Short symbol ("USDT", "ETH"); the bare ticker when unknown. */
    public static function symbol(string $ticker): string
    {
        return Terms::symbol($ticker);
    }

    /** The icon file in the core icon set (liddie-core/assets/coins), null for an unknown ticker. */
    public static function icon(string $ticker): ?string
    {
        return Terms::iconFile($ticker);
    }
}
