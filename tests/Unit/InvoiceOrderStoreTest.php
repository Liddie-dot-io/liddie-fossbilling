<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Billing\InvoiceSnapshot;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use PHPUnit\Framework\TestCase;

/**
 * The invoice store is where "paid exactly once" lives: one conditional UPDATE, then the
 * FOSSBilling credit under a lock, completed by a retry when it failed half way.
 */
final class InvoiceOrderStoreTest extends TestCase
{
    private Harness $h;
    private InvoiceOrderStore $store;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->h->billing->add(Fixtures::INVOICE);
        $this->store = $this->h->gateway()->orders();
    }

    public function testFindMapsAnUnpaidInvoiceToAPendingOrderWithTheStorePrefix(): void
    {
        $order = $this->store->find((string) Fixtures::INVOICE);

        self::assertNotNull($order);
        self::assertSame('fb-7', $order->reference);
        self::assertSame('49.90', $order->amount);
        self::assertSame('USD', $order->currency);
        self::assertSame(OrderState::Pending, $order->state);
        self::assertSame([], $order->paymentIds);
    }

    public function testFindRefusesIdsThatAreNotInvoiceIds(): void
    {
        foreach (['0', '-1', '7 OR 1=1', 'fb-7', '', '07', '1e3'] as $id) {
            self::assertNull($this->store->find($id), $id);
        }
        self::assertNull($this->store->find('99'));
    }

    public function testInvoicePaidOrCancelledInFossBillingIsNotPayableByTheCore(): void
    {
        $this->h->billing->setStatus(Fixtures::INVOICE, InvoiceSnapshot::CANCELED);

        self::assertSame(OrderState::Other, $this->store->find((string) Fixtures::INVOICE)?->state);
    }

    public function testAZeroTotalIsReportedAsNotChargeable(): void
    {
        $this->h->billing->add(8, '0.00');

        self::assertSame('0.00', $this->store->find('8')?->amount);
    }

    public function testAttachingIsIdempotentAndAPaymentCannotMoveToAnotherInvoice(): void
    {
        $this->h->billing->add(8);
        $this->store->attachPayment('7', Fixtures::PAYMENT);
        $this->store->attachPayment('7', Fixtures::PAYMENT);

        self::assertSame([Fixtures::PAYMENT], $this->store->find('7')?->paymentIds);
        $this->expectException(\RuntimeException::class);
        $this->store->attachPayment('8', Fixtures::PAYMENT);
    }

    public function testMarkPaidWinsOnceAndCreditsTheInvoiceOnce(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);

        self::assertTrue($this->store->markPaid('7', Fixtures::PAYMENT));
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT));
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT_2));

        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
        $row = $this->h->row();
        self::assertSame(1, Row::int($row['paid_transitions'] ?? 0));
        self::assertSame(Fixtures::PAYMENT, $row['paid_by_payment_id'] ?? null);
        self::assertSame(InvoiceOrderStore::FULFILMENT_DONE, $row['fulfilment'] ?? null);
        self::assertSame(Fixtures::GATEWAY, $this->h->billing->applied[0]['gatewayId']);
    }

    public function testACreditThatFailedAfterTheTransitionIsCompletedByTheRetryOfTheSamePaymentOnly(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);
        $this->h->billing->failNext = 1;

        try {
            $this->store->markPaid('7', Fixtures::PAYMENT);
            self::fail('The FOSSBilling failure must propagate so the delivery is retried');
        } catch (\RuntimeException) {
        }
        self::assertSame(InvoiceOrderStore::FULFILMENT_DUE, $this->h->row()['fulfilment'] ?? null);
        self::assertSame([7], $this->store->dueFulfilments());

        // Another payment cannot ride on the pending credit.
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT_2));
        self::assertSame(0, $this->h->billing->credits(Fixtures::INVOICE));

        // The retry of the winner finishes it, once.
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT));
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT));
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
        self::assertSame(1, Row::int($this->h->row()['paid_transitions'] ?? 0));
        self::assertSame([], $this->store->dueFulfilments());
    }

    public function testHoldForReviewFlagsThePendingInvoiceAndNeverUnpaysAPaidOne(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);

        self::assertTrue($this->store->holdForReview('7'));
        self::assertSame(OrderState::OnHold, $this->store->find('7')?->state);
        self::assertSame(1, Row::int($this->h->row()['needs_review'] ?? 0));

        // A held invoice can still be paid by a verified settlement.
        self::assertTrue($this->store->markPaid('7', Fixtures::PAYMENT));
        self::assertFalse($this->store->holdForReview('7'));
        self::assertSame(OrderState::Paid, $this->store->find('7')?->state);
        self::assertTrue($this->store->clearReview(7));
        self::assertSame(0, Row::int($this->h->row()['needs_review'] ?? 1));
    }

    public function testReconcileListsOnlyInvoicesWithAPaymentThatCanStillBePaid(): void
    {
        $this->h->billing->add(8);
        $this->h->billing->add(9);
        $this->store->attachPayment('7', Fixtures::PAYMENT);
        $this->store->attachPayment('8', Fixtures::PAYMENT_2);
        $this->h->billing->setStatus(8, InvoiceSnapshot::PAID);

        $orders = $this->store->findAwaitingPayment($this->h->clock->now()->modify('-1 day'), 50);

        self::assertSame(['7'], array_map(static fn ($o): string => $o->id, $orders));
        self::assertNotNull($this->h->row(8)['checked_at'] ?? null, 'An invoice paid elsewhere is marked checked');
    }

    public function testPaymentLookupOnlyKnowsPaymentsThisStoreCreated(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);

        self::assertSame(7, $this->store->invoiceOfPayment(Fixtures::PAYMENT));
        self::assertNull($this->store->invoiceOfPayment(Fixtures::PAYMENT_2));
    }
}
