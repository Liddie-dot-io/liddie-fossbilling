<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;

final class ApplyResult
{
    public function __construct(
        public readonly Decision $decision,
        /** True when this call moved the order to Paid. */
        public readonly bool $markedPaid,
        /** True when this call moved the order to OnHold. */
        public readonly bool $heldForReview,
        /**
         * The read-back payment status the decision was made from (an upper-case word), or
         * null when it was absent or odd. Display only: it picks the payer's wording for an
         * open payment and never decides anything about money.
         */
        public readonly ?string $paymentStatus = null,
    ) {
    }

    public function withPaymentStatus(mixed $status): self
    {
        $status = \is_string($status) && preg_match('/^[A-Z_]{2,32}$/D', $status) === 1 ? $status : null;

        return new self($this->decision, $this->markedPaid, $this->heldForReview, $status);
    }
}
