<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Admin\Dashboard;
use LiddieFOSSBilling\Admin\Maintenance;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use PHPUnit\Framework\TestCase;

/** The scheduled job (FOSSBilling cron hook and liddie:reconcile) and the admin overview. */
final class MaintenanceTest extends TestCase
{
    private Harness $h;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->h->billing->add(Fixtures::INVOICE);
        $this->h->gateway()->orders()->attachPayment('7', Fixtures::PAYMENT);
    }

    public function testReconcileHealsALostWebhookFromTheReadBackOnce(): void
    {
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED')), Fixtures::ok(Fixtures::payment('FINISHED'))]);

        $first = (new Maintenance($this->h->gateway()))->run();
        $second = (new Maintenance($this->h->gateway()))->run();

        self::assertSame(1, $first['paid']);
        self::assertSame(0, $second['paid']);
        self::assertSame(0, $second['checked'], 'A paid invoice is no longer checked');
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
    }

    public function testAPaymentStillSweepingIsLeftForTheNextRun(): void
    {
        $this->h->script([Fixtures::ok(Fixtures::payment('SWEEP_QUEUED'))]);

        $report = (new Maintenance($this->h->gateway()))->run();

        self::assertSame(1, $report['checked']);
        self::assertSame(0, $report['paid']);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testADueCreditIsCompletedByTheJobAndCountedUntilThen(): void
    {
        $orders = $this->h->gateway()->orders();
        $this->h->billing->failNext = 2;
        try {
            $orders->markPaid('7', Fixtures::PAYMENT);
        } catch (\RuntimeException) {
        }

        $failed = (new Maintenance($this->h->gateway()))->run();
        self::assertSame(1, $failed['failures']);
        self::assertSame(1, $failed['stillDue']);
        self::assertSame(1, (new Dashboard($this->h->db))->counts()['due']);

        $healed = (new Maintenance($this->h->gateway()))->run();
        self::assertSame(1, $healed['completed']);
        self::assertSame(0, $healed['stillDue']);
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
        self::assertStringContainsString('could not be applied to its invoice yet; it will be retried: simulated FOSSBilling failure', $this->h->log->dump(), 'The reason is logged, not only the exception class');
        $notes = array_map(static fn (array $r): string => \LiddieFOSSBilling\Db\Row::str($r['note']), $this->h->db->fetchAll('SELECT note FROM liddie_note WHERE invoice_id = 7'));
        self::assertContains('The verified Liddie payment could not be applied to the invoice yet; the scheduled check retries it. Reason: simulated FOSSBilling failure while applying the payment', $notes, 'The admin page names the reason');
    }

    public function testEdgeChallengeStopsTheRunEarlyAndChangesNothing(): void
    {
        $this->h->script([ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge()]);

        $report = (new Maintenance($this->h->gateway()))->run();

        self::assertSame('edge_challenge', $report['stopped']);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testDashboardListsReviewFirstWithNotes(): void
    {
        $this->h->billing->add(8);
        $orders = $this->h->gateway()->orders();
        $orders->attachPayment('8', Fixtures::PAYMENT_2);
        $orders->holdForReview('8');
        $orders->addNote('8', 'Liddie payment needs review.');

        $dashboard = new Dashboard($this->h->db);
        $recent = $dashboard->recent();

        self::assertSame(8, $recent[0]['invoiceId']);
        self::assertTrue($recent[0]['needsReview']);
        self::assertSame('Liddie payment needs review.', $recent[0]['notes'][0]['note']);
        self::assertSame(['awaiting' => 2, 'review' => 1, 'paid' => 0, 'due' => 0], $dashboard->counts());
    }
    /**
     * FB-V2-03: the Liddie payment column said "Awaiting payment" for payments that had settled
     * (a full payment on a closed invoice, an underpaid or expired one). It names the state of
     * the invoice's Liddie payment with the core status word.
     */
    public function testDashboardNamesTheLiddiePaymentStateNotAwaitingForASettledPayment(): void
    {
        $orders = $this->h->gateway()->orders();
        $events = $this->h->gateway()->events();
        $cases = [
            // invoice => [event outcome recorded by the core for its latest payment, expected status]
            20 => ['orphan:', 'paid', 'Paid'],
            21 => ['underpaid:', 'underpaid', 'Underpaid'],
            22 => ['expired:', 'expired', 'Expired'],
            23 => ['cancelled:', 'cancelled', 'Cancelled'],
            24 => ['partial:', 'partially_paid', 'Partially paid'],
            25 => ['review:', 'under_review', 'Under review'],
            26 => [null, 'awaiting_payment', 'Awaiting payment'],
        ];
        foreach ($cases as $invoiceId => [$outcome, $status, $label]) {
            $this->h->billing->add($invoiceId);
            $paymentId = sprintf('6b2400000000000000%06d', $invoiceId);
            $orders->attachPayment((string) $invoiceId, $paymentId);
            if ($outcome !== null) {
                $events->remember('liddie:' . $invoiceId . ':' . $outcome . $paymentId . ($outcome === 'partial:' ? ':0.1' : ($outcome === 'underpaid:' || $outcome === 'review:' ? ':0123456789abcdef' : '')));
            }
        }
        // A payment that expired and then settled from a late deposit is paid, not expired.
        $events->remember('liddie:22:paid:6b2400000000000000000022');
        $cases[22] = [null, 'paid', 'Paid'];
        // Another payment's outcome never labels the latest one.
        $this->h->billing->add(27);
        $orders->attachPayment('27', '6b2400000000000000000099');
        $orders->attachPayment('27', '6b2400000000000000000027');
        $events->remember('liddie:27:paid:6b2400000000000000000099');
        $cases[27] = [null, 'awaiting_payment', 'Awaiting payment'];
        // A payment that settled on an invoice FOSSBilling had already closed is not credited and
        // waits for a person: it is under review, never "Awaiting payment" (no core outcome key).
        foreach ([28 => 'canceled', 29 => 'refunded', 30 => 'paid'] as $closedId => $closedStatus) {
            $this->h->billing->add($closedId, '49.90', 'USD', $closedStatus);
            $settled = sprintf('6b2400000000000000%06d', $closedId);
            $orders->attachPayment((string) $closedId, $settled);
            self::assertFalse($orders->markPaid((string) $closedId, $settled));
            $cases[$closedId] = [null, 'under_review', 'Under review'];
        }

        $rows = [];
        foreach ((new Dashboard($this->h->db))->recent(50) as $row) {
            $rows[$row['invoiceId']] = $row;
        }

        foreach ($cases as $invoiceId => [, $status, $label]) {
            self::assertArrayHasKey($invoiceId, $rows);
            self::assertSame($status, $rows[$invoiceId]['paymentStatus'], 'invoice ' . $invoiceId);
            self::assertSame($label, $rows[$invoiceId]['paymentLabel'], 'invoice ' . $invoiceId);
        }
    }

    public function testDashboardReadsTheInvoiceStatusSeparatelyFromThePaymentState(): void
    {
        $this->h->db->execute('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
        $this->h->db->execute("INSERT INTO invoice (id, status) VALUES (7, 'paid'), (8, 'canceled')");

        $statuses = (new Dashboard($this->h->db))->invoiceStatuses([7, 8, 9, 0]);

        self::assertSame([7 => 'paid', 8 => 'canceled'], $statuses);
        self::assertSame([], (new Dashboard($this->h->db))->invoiceStatuses([]));
    }

    public function testDashboardNamesTheOfferedCoinsWithTheMinimumInTheStoreCurrencyWhenKnown(): void
    {
        $this->h->seedMinimums(['LTC' => '5', 'USDT_TRC20' => '25']);
        $minimums = $this->h->gateway()->minimums();

        self::assertSame([
            ['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => 'Minimum 5.00 USD'],
            ['code' => 'USDT_TRC20', 'name' => 'USDT (Tron)', 'minimum' => 'Minimum 25.00 USD'],
            ['code' => 'XRP', 'name' => 'XRP (XRP Ledger)', 'minimum' => null],
        ], Dashboard::offeredCurrencies(['LTC', 'USDT_TRC20', 'XRP'], $minimums, 'USD'));

        // A EUR store: the published USD figure until Liddie stated a EUR one, then EUR for every coin.
        self::assertSame('Minimum 25.00 USD', Dashboard::offeredCurrencies(['USDT_TRC20'], $minimums, 'EUR')[0]['minimum']);
        $minimums->learn(new \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed('below_minimum', 'x', null, '5', true, '4.6', 'EUR'), 'LTC');
        self::assertSame([
            ['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => 'Minimum 4.60 EUR'],
            ['code' => 'USDT_TRC20', 'name' => 'USDT (Tron)', 'minimum' => 'Minimum 23.00 EUR'],
        ], Dashboard::offeredCurrencies(['LTC', 'USDT_TRC20'], $minimums, 'EUR'));
        self::assertSame([['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => null]], Dashboard::offeredCurrencies(['LTC'], null, 'EUR'));
    }
}
