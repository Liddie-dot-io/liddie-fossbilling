<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

/**
 * The payment could not be started. `$reason` is a stable code the adapter maps to a
 * translated, generic message for the payer; the details were logged for the merchant.
 */
final class PaymentCreationFailed extends \RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';
    public const ORDER_NOT_FOUND = 'order_not_found';
    public const ORDER_NOT_PAYABLE = 'order_not_payable';
    public const UNSUPPORTED_CURRENCY = 'unsupported_currency';
    public const INVALID_AMOUNT = 'invalid_amount';
    public const ORDER_CHANGED = 'order_changed';
    /** Temporary: Liddie unreachable, rate limited or challenged at the edge. The payer may try again shortly. */
    public const TEMPORARY = 'temporary';
    /** The merchant must fix the configuration (key, permissions, display currency). */
    public const CONFIGURATION = 'configuration';
    public const REJECTED = 'rejected';
    /**
     * The total is below the Liddie minimum for the payment method. Decided from an error
     * code that says so, or from a code-less 400 corroborated by the published minimums;
     * never from the error text.
     */
    public const BELOW_MINIMUM = 'below_minimum';

    /**
     * @param string|null $minimumUsd For BELOW_MINIMUM: the minimum in USD when it could be read.
     * @param bool $minimumCertain For BELOW_MINIMUM: false when a code-less refusal of a EUR total
     *     inside the exchange-rate band only probably means the minimum (say "may be below").
     * @param string|null $minimumAmount For BELOW_MINIMUM: the minimum Liddie stated in the order's
     *     own currency (plain decimal, rounded up to the cent by Liddie), when its coded refusal
     *     carried one that passed validation. Prefer it to the USD figure.
     * @param string|null $minimumCurrency The ISO code of $minimumAmount (always the order currency).
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        ?\Throwable $previous = null,
        public readonly ?string $minimumUsd = null,
        public readonly bool $minimumCertain = true,
        public readonly ?string $minimumAmount = null,
        public readonly ?string $minimumCurrency = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The minimum to show, in the order currency when Liddie stated it, else in USD:
     * [plain decimal, ISO code], or null when no figure is known.
     *
     * @return array{0: string, 1: string}|null
     */
    public function minimumFigure(): ?array
    {
        if ($this->minimumAmount !== null && $this->minimumCurrency !== null) {
            return [$this->minimumAmount, $this->minimumCurrency];
        }

        return $this->minimumUsd !== null ? [$this->minimumUsd, 'USD'] : null;
    }
}
