<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n;

/**
 * What the payer is paying, which decides the noun of every payer sentence: a store order
 * (WooCommerce, PrestaShop, OpenCart) or an invoice (FOSSBilling). An adapter picks its
 * context once and passes it to CustomerMessages; the nouns themselves are Terms::ORDER and
 * Terms::INVOICE.
 */
enum PayerContext: string
{
    case Order = 'order';
    case Invoice = 'invoice';

    /** The noun of this context, from the term table ("order", "invoice"). */
    public function noun(): string
    {
        return match ($this) {
            self::Order => Terms::ORDER,
            self::Invoice => Terms::INVOICE,
        };
    }
}
