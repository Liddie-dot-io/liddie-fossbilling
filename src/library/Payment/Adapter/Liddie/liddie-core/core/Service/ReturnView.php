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
     * After a failed read the _CHECK_AGAIN sentence also wins over the closed-order one
     * ($orderClosed): "place a new order from your cart" is an action the failed-read page does
     * not offer, and the closing may itself rest on a status Liddie has not confirmed just now.
     *
     * @param bool $paymentOffered False when the adapter withholds the payment step for a reason
     *     of its own (it never turns a view that may not offer one into one that does).
     */
    public function message(PayerContext $context = PayerContext::Order, bool $onPaymentPage = false, bool $orderClosed = false, bool $paymentOffered = true): string
    {
        return CustomerMessages::forStatus($this->status, $context, $onPaymentPage, $orderClosed && !$this->readFailed, $paymentOffered && $this->mayOfferPayment());
    }

    /**
     * The figures to show for the order's latest payment (Requested, Received, Remaining with
     * the coin; null for an unknown one), on a LIVE view as well as after a failed read. They
     * come from the last confirmed snapshot, which the read that built this view has just been
     * merged into: Received never goes down for a payment (a stale lower read keeps the larger
     * confirmed figure), Remaining is derived from that Received, and a Received of zero for a
     * payment that took money reads as unknown (Terms::FIGURE_NOT_CONFIRMED), never "0". Show
     * these instead of the raw figures of the latest read: a stale read can understate Received
     * and so overstate Remaining, and the payer could send too much.
     *
     * @return array{requested: string|null, received: string|null, remaining: string|null}
     */
    public function figures(): array
    {
        return $this->lastConfirmed?->figures() ?? ['requested' => null, 'received' => null, 'remaining' => null];
    }

    /**
     * figures() with the coin symbol instead of the ticker ("10 USDT", not "10 USDT_TRC20";
     * PaymentSnapshot::displayFigures()), ready to print on a payer page.
     *
     * @return array{requested: string|null, received: string|null, remaining: string|null}
     */
    public function displayFigures(): array
    {
        return $this->lastConfirmed?->displayFigures() ?? ['requested' => null, 'received' => null, 'remaining' => null];
    }
}
