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
    /** Back from the checkout after the payment expired or was cancelled, one coin or none: a link to pay again, nothing started. */
    public const PAY_AGAIN = 'pay_again';

    /**
     * @param list<string> $coins Tickers the payer can pick on this view (empty: no picker).
     * @param 'info'|'success'|'warning'|'danger'|null $tone
     * @param string|null $reason For REFUSED: the core's PaymentCreationFailed reason code (below_minimum, temporary, ...).
     * @param string|null $openCoin For CONFIRM_SWITCH: the coin of the open payment.
     * @param string|null $switchToken For CONFIRM_SWITCH: the token the confirm link carries.
     * @param array<string, \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumHint> $minimums Per coin: where the invoice total stands against its minimum (core prefetch, invoice currency).
     * @param string|null $notice For REDIRECT: something the payer must read before paying (a partial
     *     payment, a replaced payment). The page is then never redirected automatically.
     * @param list<string> $blocked Coins that cannot be picked (certainly below their minimum, or just refused).
     * @param list<array{0: string, 1: string}> $figures For REDIRECT with a partial payment, or STATUS of a payment
     *     that received less than the invoice total: label and value rows ("Received", "Remaining")
     *     shown under the notice or the status sentence.
     * @param string|null $label The core status word of the payment ("Underpaid", "Paid", "Expired"), shown above the
     *     sentence: on every STATUS view, and on PAY_AGAIN or CHOOSE after a payment that expired or was cancelled.
     * @param string|null $note For STATUS: shown under the sentence and figures; the core notice that Liddie
     *     could not be read and the status and figures are the last confirmed ones (no payment step is offered).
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
        public readonly array $minimums = [],
        public readonly ?string $notice = null,
        public readonly array $blocked = [],
        public readonly array $figures = [],
        public readonly ?string $label = null,
        public readonly ?string $note = null,
    ) {
    }

    public function isBlocked(string $coin): bool
    {
        return \in_array($coin, $this->blocked, true);
    }
}
