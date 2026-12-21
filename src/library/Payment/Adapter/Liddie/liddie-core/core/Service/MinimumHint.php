<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;

/**
 * What the checkout shows for one coin before the payer clicks: whether to disable it
 * and which minimum line to print under it.
 */
final class MinimumHint
{
    /**
     * @param MinimumCheck::MET|MinimumCheck::BELOW|MinimumCheck::UNCERTAIN|MinimumCheck::UNKNOWN $status
     * @param string|null $amount The minimum in the store currency ($currency), null when none is known in it.
     * @param string|null $line The English source line from Terms::MINIMUM_LINE ("Minimum 23.00 EUR"), null when no figure is known in the store currency.
     * @param string|null $publishedUsd For a disabled coin with no figure in the store currency: the USD minimum Liddie
     *                                  itself gave (its published list, or the USD minimum of the refusal that disabled it),
     *                                  so the payer can still be quoted a true figure. Never a conversion. Null otherwise.
     */
    public function __construct(
        public readonly ?string $ticker,
        public readonly string $status,
        public readonly ?string $amount,
        public readonly string $currency,
        public readonly ?string $line,
        public readonly ?string $publishedUsd = null,
    ) {
    }

    /**
     * The figure to quote to the payer, with its ISO currency: the minimum in the store
     * currency when one is known, else Liddie's USD figure for a disabled coin ("minimum
     * 25.00 USD"), else null. Never compare quotes of different coins: their currencies can differ.
     *
     * @return array{amount: string, currency: string}|null
     */
    public function quote(): ?array
    {
        if ($this->amount !== null) {
            return ['amount' => $this->amount, 'currency' => $this->currency];
        }

        return $this->publishedUsd === null ? null : ['amount' => $this->publishedUsd, 'currency' => 'USD'];
    }

    /** "Minimum 23.00 EUR", or "Minimum 25.00 USD" for a disabled coin with no figure in the store currency (quote()); null without a figure. */
    public function quoteLine(): ?string
    {
        $quote = $this->quote();

        return $quote === null ? null : Terms::minimumLine($quote['amount'], $quote['currency']);
    }

    /** Disable the coin: the total is certainly below its minimum. */
    public function isDisabled(): bool
    {
        return $this->status === MinimumCheck::BELOW;
    }

    /** Print the minimum line: the total is below or close to the minimum and a figure is known. */
    public function showsLine(): bool
    {
        return $this->line !== null && ($this->status === MinimumCheck::BELOW || $this->status === MinimumCheck::UNCERTAIN);
    }
}
