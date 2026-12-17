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
    /** The payer picked another coin while an unfunded payment is open: confirm before it is cancelled. */
    public const CONFIRM_SWITCH = 'confirm_switch';

    /**
     * @param list<string> $coins Tickers the payer can pick (empty when Liddie's checkout lets the payer choose).
     * @param 'info'|'success'|'warning'|'danger'|null $tone
     * @param string|null $reason For REFUSED: the core's PaymentCreationFailed reason code (below_minimum, temporary, ...).
     * @param string|null $openCoin For CONFIRM_SWITCH: the coin of the open payment.
     * @param string|null $switchToken For CONFIRM_SWITCH: the token the confirm link carries.
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $coins,
        public readonly ?string $selected = null,
        public readonly ?string $message = null,
        public readonly ?string $tone = null,
        public readonly ?string $checkoutUrl = null,
        public readonly bool $resumed = false,
        public readonly ?string $reason = null,
        public readonly ?string $openCoin = null,
        public readonly ?string $switchToken = null,
    ) {
    }
}
