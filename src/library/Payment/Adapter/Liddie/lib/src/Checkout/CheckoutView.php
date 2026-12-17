<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

/**
 * What the checkout box shows. Built by CheckoutFlow, rendered by CheckoutRenderer.
 */
final class CheckoutView
{
    public const CHOOSE = 'choose';
    public const REDIRECT = 'redirect';
    public const REFUSED = 'refused';
    public const STATUS = 'status';

    /**
     * @param list<string> $coins Tickers the payer can pick (empty when Liddie's checkout lets the payer choose).
     * @param 'info'|'success'|'warning'|'danger'|null $tone
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $coins,
        public readonly ?string $selected = null,
        public readonly ?string $message = null,
        public readonly ?string $tone = null,
        public readonly ?string $checkoutUrl = null,
        public readonly bool $resumed = false,
    ) {
    }
}
