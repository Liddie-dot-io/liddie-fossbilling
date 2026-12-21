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

    /**
     * FB-V3: the admin list quoted the published USD minimums to a merchant whose Liddie account
     * bills in EUR, figures Liddie never applies to that merchant. The figure is in the display
     * currency Liddie proved, and omitted until it is known.
     */
    public function testDashboardQuotesMinimumsOnlyInTheProvenDisplayCurrency(): void
    {
        $this->h->seedMinimums(['LTC' => '5', 'USDT_TRC20' => '25']);
        $minimums = $this->h->gateway()->minimums();

        // Display currency unknown: no figure at all, never the USD one.
        self::assertSame([
            ['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => null],
            ['code' => 'USDT_TRC20', 'name' => 'USDT (Tron)', 'minimum' => null],
        ], Dashboard::offeredCurrencies(['LTC', 'USDT_TRC20'], $minimums, null));

        // An account that bills in USD: the published USD figure is the one Liddie applies.
        self::assertSame([
            ['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => 'Minimum 5.00 USD'],
            ['code' => 'USDT_TRC20', 'name' => 'USDT (Tron)', 'minimum' => 'Minimum 25.00 USD'],
            ['code' => 'XRP', 'name' => 'XRP (XRP Ledger)', 'minimum' => null],
        ], Dashboard::offeredCurrencies(['LTC', 'USDT_TRC20', 'XRP'], $minimums, 'USD'));

        // An account that bills in EUR: no figure until one is known in EUR, then EUR for every coin.
        self::assertNull(Dashboard::offeredCurrencies(['USDT_TRC20'], $minimums, 'EUR')[0]['minimum']);
        $minimums->learn(new \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed('below_minimum', 'x', null, '5', true, '4.6', 'EUR'), 'LTC');
        self::assertSame([
            ['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => 'Minimum 4.60 EUR'],
            ['code' => 'USDT_TRC20', 'name' => 'USDT (Tron)', 'minimum' => 'Minimum 23.00 EUR'],
        ], Dashboard::offeredCurrencies(['LTC', 'USDT_TRC20'], $minimums, 'EUR'));
        self::assertSame([['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => null]], Dashboard::offeredCurrencies(['LTC'], null, 'EUR'));
        self::assertSame([['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => null]], Dashboard::offeredCurrencies(['LTC'], $minimums, 'eur<'), 'A malformed code is never printed');
    }

    public function testTheDisplayCurrencyIsRecordedOnlyFromWhatLiddieProved(): void
    {
        $alerts = new \LiddieFOSSBilling\Admin\StoreAlerts($this->h->db, $this->h->clock);
        self::assertNull($alerts->displayCurrency());

        $alerts->recordCreated('eur');
        self::assertSame('EUR', $alerts->displayCurrency(), 'A payment Liddie created proves the display currency');
        $alerts->recordCreated('USD');
        self::assertSame('USD', $alerts->displayCurrency(), 'The latest proof wins');
        $alerts->recordCreated('E<1');
        self::assertSame('USD', $alerts->displayCurrency(), 'Nothing malformed is stored');

        // Payments created before the record existed: the currency of the latest one.
        $dashboard = new Dashboard($this->h->db);
        self::assertNull($dashboard->latestPaymentCurrency(), 'No invoice table read is fatal');
        $this->h->db->execute('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, currency TEXT)');
        self::assertNull($dashboard->latestPaymentCurrency());
        $this->h->db->execute("INSERT INTO invoice (id, status, currency) VALUES (40, 'unpaid', 'USD'), (41, 'unpaid', 'eur')");
        $this->h->gateway()->orders()->attachPayment('40', '6b2400000000000000000040');
        $this->h->gateway()->orders()->attachPayment('41', '6b2400000000000000000041');
        self::assertSame('EUR', $dashboard->latestPaymentCurrency());
    }

    /** FB-V3: one state showed "Under review" next to "Needs review"; one word per state. */
    public function testAReviewedPaymentShowsTheCoreReviewWordOnce(): void
    {
        $orders = $this->h->gateway()->orders();
        $this->h->billing->add(30, '49.90', 'USD', 'canceled');
        $orders->attachPayment('30', '6b2400000000000000000030');
        self::assertFalse($orders->markPaid('30', '6b2400000000000000000030'));
        $this->h->billing->add(31);
        $orders->attachPayment('31', '6b2400000000000000000031');
        $this->h->gateway()->events()->remember('liddie:31:paid:6b2400000000000000000031');
        $this->h->db->execute('UPDATE liddie_invoice SET needs_review = 1 WHERE invoice_id = 31');

        $rows = [];
        foreach ((new Dashboard($this->h->db))->recent() as $row) {
            $rows[$row['invoiceId']] = $row;
        }

        self::assertSame('Under review', $rows[30]['paymentLabel']);
        self::assertTrue($rows[30]['needsReview']);
        self::assertFalse($rows[30]['reviewBadge'], 'No second badge repeating the state');
        self::assertSame('Paid', $rows[31]['paymentLabel']);
        self::assertTrue($rows[31]['reviewBadge'], 'A paid payment flagged for review says so once');
    }

    /** Round-2 verifier: a held Underpaid invoice showed "Underpaid" and "Under review" side by side. */
    public function testAHeldUnderpaidInvoiceShowsOneBadgeAndKeepsMarkReviewed(): void
    {
        $orders = $this->h->gateway()->orders();
        $this->h->billing->add(32);
        $orders->attachPayment('32', '6b2400000000000000000032');
        $this->h->gateway()->events()->remember('liddie:32:underpaid:6b2400000000000000000032');
        self::assertTrue($orders->holdForReview('32'));

        $rows = [];
        foreach ((new Dashboard($this->h->db))->recent() as $row) {
            $rows[$row['invoiceId']] = $row;
        }

        self::assertSame('Underpaid', $rows[32]['paymentLabel']);
        self::assertTrue($rows[32]['needsReview'], 'Mark reviewed is still offered');
        self::assertFalse($rows[32]['reviewBadge'], 'One badge: Underpaid already says the merchant must act');
    }

    public function testAGatewayStillNamedLiddieGetsTheCoreTitleOnceAndAMerchantTitleIsKept(): void
    {
        $this->h->db->execute('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT, gateway TEXT)');
        $this->h->db->execute("INSERT INTO pay_gateway (id, name, gateway) VALUES (1, 'Liddie', 'Liddie'), (2, 'Bitcoin and more', 'Liddie'), (3, 'Liddie', 'Custom')");

        self::assertSame(1, \LiddieFOSSBilling\Admin\DefaultTitle::apply($this->h->db));
        $names = [];
        foreach ($this->h->db->fetchAll('SELECT id, name FROM pay_gateway ORDER BY id') as $row) {
            $names[\LiddieFOSSBilling\Db\Row::int($row['id'] ?? null)] = $row['name'];
        }
        self::assertSame([1 => 'Pay with crypto', 2 => 'Bitcoin and more', 3 => 'Liddie'], $names);

        // A merchant who renames it back to "Liddie" keeps that name.
        $this->h->db->execute("UPDATE pay_gateway SET name = 'Liddie' WHERE id = 1");
        self::assertSame(0, \LiddieFOSSBilling\Admin\DefaultTitle::apply($this->h->db));
        self::assertSame('Liddie', $this->h->db->fetchRow('SELECT name FROM pay_gateway WHERE id = 1')['name'] ?? null);
    }
    /**
     * A lifetime saved in seconds (up to 0.2.1) moves once to the minutes field; an invalid
     * value, another gateway, a config that is not JSON and an already moved config are left
     * as they are, and every other key (the credentials) is kept byte for byte.
     */
    public function testALifetimeSavedInSecondsMovesToMinutesOnce(): void
    {
        $this->h->db->execute('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, config TEXT)');
        $rows = [
            1 => ['Liddie', '{"test_api_key":"lid_test_x\\/y","expires_in":"3600","test_mode":"1"}'],
            2 => ['Liddie', '{"expires_in":"90"}'],
            3 => ['Liddie', '{"expires_in":"5"}'],
            4 => ['Liddie', '{"expires_in":"3600","expires_in_minutes":"10"}'],
            5 => ['Custom', '{"expires_in":"3600"}'],
            6 => ['Liddie', '{not json'],
            7 => ['Liddie', '{"expires_in":""}'],
            8 => ['Liddie', '{"pay_currencies":["LTC"]}'],
        ];
        foreach ($rows as $id => [$gateway, $config]) {
            $this->h->db->execute('INSERT INTO pay_gateway (id, gateway, config) VALUES (?, ?, ?)', [$id, $gateway, $config]);
        }

        self::assertSame(3, \LiddieFOSSBilling\Admin\LifetimeMinutes::apply($this->h->db));

        $stored = [];
        foreach ($this->h->db->fetchAll('SELECT id, config FROM pay_gateway ORDER BY id') as $row) {
            $stored[\LiddieFOSSBilling\Db\Row::int($row['id'] ?? null)] = \is_string($row['config'] ?? null) ? $row['config'] : '';
        }
        self::assertSame(['test_api_key' => 'lid_test_x/y', 'test_mode' => '1', 'expires_in_minutes' => '60'], json_decode($stored[1], true));
        self::assertSame(['expires_in_minutes' => '2'], json_decode($stored[2], true), 'Rounded half up, as the gateway read it before');
        self::assertSame($rows[3][1], $stored[3], 'An invalid value stays and keeps being reported');
        self::assertSame($rows[4][1], $stored[4], 'A config with the minutes field is never touched');
        self::assertSame($rows[5][1], $stored[5], 'Another gateway is never touched');
        self::assertSame($rows[6][1], $stored[6]);
        self::assertSame(['expires_in_minutes' => ''], json_decode($stored[7], true));
        self::assertSame($rows[8][1], $stored[8]);

        self::assertSame(0, \LiddieFOSSBilling\Admin\LifetimeMinutes::apply($this->h->db), 'Moved once');
        $moved = \LiddieFOSSBilling\Config\GatewayConfig::fromArray((array) json_decode($stored[1], true));
        self::assertSame(3600, $moved->expiresInSeconds, 'The same lifetime before and after the move');
    }

    public function testTheLifetimeMoveNeverThrowsWithoutTheGatewayTable(): void
    {
        self::assertSame(0, \LiddieFOSSBilling\Admin\LifetimeMinutes::apply($this->h->db));
    }

    /**
     * Core 0.3.1 reads min-orders?fiat= in the store currency and caches each currency on its own
     * key: the job warms the list in FOSSBilling's default currency and in the account's display
     * currency, the lists a payment page reads, each once.
     */
    public function testTheJobWarmsTheMinimumsInTheDefaultAndTheDisplayCurrency(): void
    {
        $this->h->forgetMinimums();
        $this->h->db->execute('CREATE TABLE currency (code TEXT, is_default INTEGER)');
        $this->h->db->execute("INSERT INTO currency (code, is_default) VALUES ('EUR', 0), ('USD', 1)");
        (new \LiddieFOSSBilling\Admin\StoreAlerts($this->h->db, $this->h->clock))->recordCreated('EUR');
        $list = ['ok' => true, 'data' => [['currency' => 'LTC', 'minAmountUsd' => 5]]];
        $this->h->script([ScriptedTransport::json(200, $list), ScriptedTransport::json(200, $list), Fixtures::ok(Fixtures::payment('SWEEP_QUEUED'))]);

        (new Maintenance($this->h->gateway()))->run();

        $urls = array_map(static fn (array $r): string => $r['url'], $this->h->transport->requests);
        self::assertStringEndsWith('/api/v1/min-orders?fiat=USD', $urls[0] ?? '', 'The default currency first');
        self::assertStringEndsWith('/api/v1/min-orders?fiat=EUR', $urls[1] ?? '', 'Then the display currency');
        self::assertCount(2, array_filter($urls, static fn (string $u): bool => str_contains($u, 'min-orders')), 'Each list once');
    }

    public function testWithoutAKnownCurrencyTheJobWarmsThePlainList(): void
    {
        $this->h->forgetMinimums();
        $this->h->script([ScriptedTransport::json(200, ['ok' => true, 'data' => [['currency' => 'LTC', 'minAmountUsd' => 5]]]), Fixtures::ok(Fixtures::payment('SWEEP_QUEUED'))]);

        (new Maintenance($this->h->gateway()))->run();

        self::assertStringEndsWith('/api/v1/min-orders', $this->h->transport->requests[0]['url'] ?? '');
    }

    /** The EUR figure Liddie states in min-orders?fiat=EUR is the admin figure, no refusal needed first. */
    public function testDashboardQuotesTheStatedEuroMinimum(): void
    {
        $this->h->seedMinimums(['LTC' => '5', 'BTC' => '25'], ['LTC' => '4.6', 'BTC' => '23']);

        self::assertSame([
            ['code' => 'LTC', 'name' => 'LTC (Litecoin)', 'minimum' => 'Minimum 4.60 EUR'],
            ['code' => 'BTC', 'name' => 'BTC (Bitcoin)', 'minimum' => 'Minimum 23.00 EUR'],
        ], Dashboard::offeredCurrencies(['LTC', 'BTC'], $this->h->gateway()->minimums(), 'EUR'));
    }
}
