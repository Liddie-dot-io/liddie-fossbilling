<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\PayerContext;

/**
 * What a return or status page shows for an order (ReturnHandler::view()).
 *
 * - $status: the payer status. After a failed read it is the last STORED state when that is
 *   final (Underpaid, Under review, Expired, Cancelled; Paid only from the order's own paid
 *   state); only an order still open reads Processing.
 * - $readFailed: Liddie could not be read (or the plugin is not configured), so $status and
 *   $lastConfirmed come from what the plugin stored (also when Liddie answered that it does not
 *   know the latest payment). Show CustomerMessages::STATUS_LAST_CONFIRMED (payer) or
 *   Terms::LAST_CONFIRMED_NOTICE (admin) with it, never a payment step, and the sentence of
 *   message(), which promises none.
 * - $lastConfirmed: the last confirmed figures of the order's latest payment (Requested,
 *   Received, Remaining, coin), or null when none were stored. Display only.
 */
final class ReturnView
{
    public function __construct(
        public readonly CustomerStatus $status,
        public readonly bool $readFailed,
        public readonly ?PaymentSnapshot $lastConfirmed,
    ) {
    }

    /**
     * Whether the page may offer a payment step (the Liddie checkout page, or a new payment
     * after a clean expiry or cancellation): only from a live read, and only for a status the
     * payer can still act on. Never after a failed read, never once money was received and
     * held (Underpaid, Under review), never for a paid order. A platform that closed the order
     * (Port\ClosesUnpaidOrders) still offers no new payment for it.
     */
    public function mayOfferPayment(): bool
    {
        return !$this->readFailed && \in_array($this->status, [CustomerStatus::AwaitingPayment, CustomerStatus::PartiallyPaid, CustomerStatus::Expired, CustomerStatus::Cancelled], true);
    }

    /**
     * The payer's status sentence (English source string, CustomerMessages) for this view: the
     * page's own variant when it offers a payment step, and the _CHECK_AGAIN variant when it
     * offers none (mayOfferPayment() false, for example after a failed read), so the sentence
     * never promises an action the page does not show. Show STATUS_LAST_CONFIRMED above it
     * when $readFailed.
     *
     * @param bool $paymentOffered False when the adapter withholds the payment step for a reason
     *     of its own (it never turns a view that may not offer one into one that does).
     */
    public function message(PayerContext $context = PayerContext::Order, bool $onPaymentPage = false, bool $orderClosed = false, bool $paymentOffered = true): string
    {
        return CustomerMessages::forStatus($this->status, $context, $onPaymentPage, $orderClosed, $paymentOffered && $this->mayOfferPayment());
    }
}
