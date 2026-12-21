<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Billing\InvoiceSnapshot;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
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

    /**
     * PS 5c9bde1 / core b705eac: invoices a webhook settled as Expired or Underpaid are never
     * marked checked, so "never checked first, lowest id first" let that backlog fill every
     * batch and a new invoice whose webhook was lost was never read.
     */
    public function testTheScheduledCheckNeverStarvesANewInvoiceBehindOlderNeverCheckedOnes(): void
    {
        $ids = range(10, 15);
        foreach ($ids as $id) {
            $this->h->billing->add($id);
            $this->store->attachPayment((string) $id, sprintf('%024x', $id));
        }
        // An old Underpaid invoice held for review stays a candidate (on hold).
        self::assertTrue($this->store->holdForReview('10'));
        $since = $this->h->clock->now()->modify('-1 day');
        $listed = fn (int $limit): array => array_map(static fn ($o): string => $o->id, $this->store->findAwaitingPayment($since, $limit));

        self::assertSame(['15'], $listed(1), 'The newest never-checked invoice is read on the next run');
        self::assertSame(['15', '14', '10'], $listed(3), 'Half the batch for the newest, the rest least recently checked (lowest id first)');
        self::assertSame(['15', '14', '13', '12', '11', '10'], $listed(50), 'Every candidate once, no duplicates');

        // Once checked, the least recently checked come first: every invoice gets its turn.
        foreach (array_reverse($ids) as $id) {
            $this->h->clock->advance(1);
            $this->store->markChecked((string) $id, $this->h->clock->now());
        }
        self::assertSame(['15', '14', '13', '12', '11', '10'], $listed(50), 'Least recently checked first');
        // A new invoice whose webhook was lost goes ahead of all of them.
        $this->h->billing->add(16);
        $this->store->attachPayment('16', sprintf('%024x', 16));
        self::assertSame(['16', '15'], $listed(2));
    }

    public function testPaymentLookupOnlyKnowsPaymentsThisStoreCreated(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);

        self::assertSame(7, $this->store->invoiceOfPayment(Fixtures::PAYMENT));
        self::assertNull($this->store->invoiceOfPayment(Fixtures::PAYMENT_2));
    }

    /** @return iterable<string, array{0: string}> */
    public static function notUnpaidStatuses(): iterable
    {
        yield 'cancelled' => [InvoiceSnapshot::CANCELED];
        yield 'refunded' => [InvoiceSnapshot::REFUNDED];
        yield 'paid by credits or an administrator' => [InvoiceSnapshot::PAID];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notUnpaidStatuses')]
    public function testASettledPaymentForAnInvoiceThatIsNoLongerUnpaidIsNeverCreditedAndIsFlaggedForReview(string $status): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);
        $this->h->billing->setStatus(Fixtures::INVOICE, $status);

        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT));
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT), 'A replay changes nothing either');

        self::assertSame(0, $this->h->billing->credits(Fixtures::INVOICE));
        $row = $this->h->row();
        self::assertSame(InvoiceOrderStore::STATE_PENDING, $row['state'] ?? null);
        self::assertSame(0, Row::int($row['paid_transitions'] ?? 1));
        self::assertSame(1, Row::int($row['needs_review'] ?? 0));
        $notes = $this->h->db->fetchAll('SELECT note FROM liddie_note WHERE invoice_id = 7');
        self::assertCount(1, $notes, 'One review note, not one per delivery');
        self::assertStringContainsString('was not credited', Row::str($notes[0]['note']));
        self::assertStringContainsString($status, Row::str($notes[0]['note']));
    }

    public function testTheTransitionStoresTheVerifiedTotalAndCurrency(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);

        self::assertTrue($this->store->markPaid('7', Fixtures::PAYMENT));

        self::assertSame('49.90', $this->h->row()['paid_amount'] ?? null);
        self::assertSame('USD', $this->h->row()['paid_currency'] ?? null);
        self::assertSame('49.90', $this->h->billing->applied[0]['verifiedTotal']);
        self::assertSame('USD', $this->h->billing->applied[0]['verifiedCurrency']);
    }

    public function testAnInvoiceEditedBetweenAFailedCreditAndItsRetryIsNotCreditedWithTheNewTotal(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);
        $this->h->billing->failNext = 1;
        try {
            $this->store->markPaid('7', Fixtures::PAYMENT);
            self::fail('The FOSSBilling failure must propagate');
        } catch (\RuntimeException) {
        }
        // An administrator edits the invoice items before the retry.
        $this->h->billing->setTotal(Fixtures::INVOICE, '99.00');

        self::assertFalse($this->store->completeFulfilment(Fixtures::INVOICE));

        self::assertSame(0, $this->h->billing->credits(Fixtures::INVOICE));
        $row = $this->h->row();
        self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $row['state'] ?? null);
        self::assertNull($row['paid_by_payment_id'] ?? null);
        self::assertSame(0, Row::int($row['paid_transitions'] ?? 1));
        self::assertSame(1, Row::int($row['needs_review'] ?? 0));
        self::assertSame([], $this->store->dueFulfilments(), 'Nothing is left due: the merchant reviews it');
        self::assertSame(OrderState::OnHold, $this->store->find('7')?->state);
    }

    public function testAnInvoiceCancelledBetweenAFailedCreditAndItsRetryIsReleasedForReview(): void
    {
        $this->store->attachPayment('7', Fixtures::PAYMENT);
        $this->h->billing->failNext = 1;
        try {
            $this->store->markPaid('7', Fixtures::PAYMENT);
            self::fail('The FOSSBilling failure must propagate');
        } catch (\RuntimeException) {
        }
        $this->h->billing->setStatus(Fixtures::INVOICE, InvoiceSnapshot::CANCELED);

        // The webhook redelivery of the same payment.
        self::assertFalse($this->store->markPaid('7', Fixtures::PAYMENT));

        self::assertSame(0, $this->h->billing->credits(Fixtures::INVOICE));
        self::assertSame(1, Row::int($this->h->row()['needs_review'] ?? 0));
        self::assertSame(OrderState::Other, $this->store->find('7')?->state);
    }

    public function testColumnsAddedAfterTheFirstReleaseAreAddedToAnExistingInstall(): void
    {
        $db = new \LiddieFOSSBilling\Db\PdoDatabase(new \PDO('sqlite::memory:'));
        // The 0.1.0 table, without the later columns.
        $db->execute('CREATE TABLE liddie_invoice (invoice_id INTEGER NOT NULL PRIMARY KEY, gateway_id INTEGER NULL, state TEXT NOT NULL DEFAULT \'pending\', paid_by_payment_id TEXT NULL, paid_transitions INTEGER NOT NULL DEFAULT 0, needs_review INTEGER NOT NULL DEFAULT 0, fulfilment TEXT NOT NULL DEFAULT \'none\', fb_transaction_id INTEGER NULL, checked_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $db->execute('INSERT INTO liddie_invoice (invoice_id, created_at, updated_at) VALUES (5, ?, ?)', ['2026-01-01 00:00:00', '2026-01-01 00:00:00']);

        \LiddieFOSSBilling\Db\Schema::ensure($db);

        $row = $db->fetchRow('SELECT * FROM liddie_invoice WHERE invoice_id = 5');
        self::assertNotNull($row);
        foreach (array_keys(\LiddieFOSSBilling\Db\Schema::COLUMNS) as $column) {
            self::assertArrayHasKey($column, $row);
        }
    }

    public function testCoreNotesAreWrittenInInvoiceWords(): void
    {
        $underpaid = sprintf(Terms::NOTE_UNDERPAID, Fixtures::PAYMENT, '0.4 LTC', '0.2 LTC', '0.2 LTC');
        self::assertSame(
            'Liddie payment 6a0000000000000000000001 status: Underpaid. Requested: 0.4 LTC. Received: 0.2 LTC. Remaining: 0.2 LTC. The invoice was not marked as paid: review it, then refund the payer or ask for the remaining amount.',
            InvoiceOrderStore::invoiceWording($underpaid),
        );
        $ended = sprintf(Terms::NOTE_UNDERPAID_ENDED, Fixtures::PAYMENT, '0.5 LTC', '0.2 LTC', '0.3 LTC', Terms::STATUS_EXPIRED);
        self::assertSame(
            'Liddie payment 6a0000000000000000000001 status: Underpaid (Expired after part of the amount was received). Requested: 0.5 LTC. Received: 0.2 LTC. Remaining: 0.3 LTC. The invoice was not marked as paid and the payer is not asked to pay the full total again: review it, then refund the payer or ask for the remaining amount.',
            InvoiceOrderStore::invoiceWording($ended),
        );
        self::assertStringNotContainsString('order', InvoiceOrderStore::invoiceWording($ended));
        self::assertStringNotContainsString('order', InvoiceOrderStore::invoiceWording($underpaid));
        self::assertSame(
            'Liddie payment 6a0000000000000000000001 needs review: the payment amount does not match the invoice total. The invoice was not marked as paid automatically.',
            InvoiceOrderStore::invoiceWording('Liddie payment 6a0000000000000000000001 needs review: the payment fiat amount does not match the order total. The order was not fulfilled automatically.'),
        );
        self::assertSame('Review flag cleared by an administrator.', InvoiceOrderStore::invoiceWording('Review flag cleared by an administrator.'));
    }
}
