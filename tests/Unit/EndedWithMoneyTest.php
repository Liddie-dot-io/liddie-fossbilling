<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Admin\Dashboard;
use LiddieFOSSBilling\Admin\Maintenance;
use LiddieFOSSBilling\Checkout\CheckoutFlow;
use LiddieFOSSBilling\Checkout\CheckoutRenderer;
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Ipn\IpnProcessor;
use LiddieFOSSBilling\Store\EventStore;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\PayerContext;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A payment that ended (EXPIRED, CANCELLED, FAILED) after part of the amount was received is
 * never a clean expiry (core 6cf150d): the invoice is held as Underpaid, the payer is never
 * offered a new payment for the full total on any path, and the admin page shows Underpaid
 * with the figures. Every source can lie: a stale "0", a missing amount, an inflated amount,
 * another payment's id, a store that cannot answer.
 */
final class EndedWithMoneyTest extends TestCase
{
    private const UNDERPAID_SENTENCE = 'Your payment was received but it is less than the invoice total. Support will contact you.';
    private const REVIEW_SENTENCE = 'Your payment was received and is being reviewed by support.';

    private Harness $h;
    private CheckoutUrls $urls;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->h->billing->add(Fixtures::INVOICE);
        $this->urls = new CheckoutUrls('https://billing.example/invoice/banklink/x?liddie_return=1', 'https://billing.example/invoice/x');
    }

    // The port

    public function testHasReadsAKeyWithoutRecordingIt(): void
    {
        $events = $this->h->gateway()->events();
        $key = 'liddie:7:received:' . Fixtures::PAYMENT;

        self::assertFalse($events->has($key));
        self::assertFalse($events->has($key), 'has() records nothing');
        self::assertTrue($events->remember($key));
        self::assertTrue($events->has($key));
        self::assertFalse($events->remember($key));
    }

    public function testHasThrowsWhenTheStoreCannotAnswerInsteadOfSayingNo(): void
    {
        $events = new EventStore($this->h->db, $this->h->clock);
        $this->h->db->execute('DROP TABLE liddie_event');

        $this->expectException(\Throwable::class);
        $events->has('liddie:7:received:' . Fixtures::PAYMENT);
    }

    public function testHasRefusesAnOversizedKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->h->gateway()->events()->has(str_repeat('k', 201));
    }

    // The payer comes back from the Liddie checkout

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function endedStatuses(): iterable
    {
        yield 'expired' => ['EXPIRED', Terms::STATUS_EXPIRED];
        yield 'cancelled' => ['CANCELLED', Terms::STATUS_CANCELLED];
        yield 'failed' => ['FAILED', Terms::STATUS_CANCELLED];
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function offeredCoins(): iterable
    {
        yield 'one coin' => [['LTC']];
        yield 'several coins' => [['DOGE', 'LTC']];
    }

    #[DataProvider('endedStatuses')]
    public function testBackFromAPaymentThatEndedAfterAPartialDepositShowsUnderpaidAndNoPaymentStep(string $status, string $word): void
    {
        foreach (self::offeredCoins() as [$coins]) {
            $this->setUp();
            $gateway = $this->h->gateway($coins);
            $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
            $this->scriptRepeated(Fixtures::payment($status, ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']));

            $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

            $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
            $this->noPaymentWasCreatedOrCancelled();
            $row = $this->h->row();
            self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $row['state'] ?? null, 'Held, never a clean expiry');
            self::assertSame(1, Row::int($row['needs_review'] ?? null));
            self::assertSame([], $this->h->billing->applied, 'Never paid');
            self::assertSame(
                [sprintf('Liddie payment %s status: Underpaid (%s after part of the amount was received). Requested: 0.5 LTC. Received: 0.2 LTC. Remaining: 0.3 LTC. The invoice was not marked as paid and the payer is not asked to pay the full total again: review it, then refund the payer or ask for the remaining amount.', Fixtures::PAYMENT, $word)],
                $this->notes(),
            );
        }
    }

    public function testAfterTheHoldThePlainLinkNeverOffersANewPaymentEvenWithoutARead(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']));
        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        // Liddie cannot be read any more: the stored state alone decides, with the last
        // confirmed figures (core snapshot of that payment) and the last-confirmed notice.
        $this->h->script(array_fill(0, 20, ScriptedTransport::edgeChallenge()));
        foreach ([[null, false], ['LTC', false], [null, true]] as [$coin, $returned]) {
            $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, $coin, $this->urls, null, true, $returned);

            $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
            self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note, 'The payer is told these are the last confirmed figures');
        }
        $this->noPaymentWasCreatedOrCancelled();
        self::assertSame([Fixtures::PAYMENT], $gateway->orders()->find('7')?->paymentIds);
    }

    public function testAfterTheHoldTheConfirmSwitchLinkCannotStartAPaymentEither(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('CANCELLED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']));
        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
        $token = CheckoutFlow::switchToken(Fixtures::hashOf(Fixtures::INVOICE), Fixtures::INVOICE, Fixtures::PAYMENT, 'DOGE');

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'DOGE', $this->urls, $token);

        $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
        $this->noPaymentWasCreatedOrCancelled();
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function lostAmounts(): iterable
    {
        yield 'stale zero' => [['amountPaid' => 0, 'amountPaidExact' => '0']];
        yield 'missing amount' => [['amountPaid' => null, 'amountPaidExact' => null]];
        yield 'negative amount' => [['amountPaid' => -0.2, 'amountPaidExact' => '-0.2']];
        yield 'malformed amount' => [['amountPaid' => 'lots', 'amountPaidExact' => '1e5']];
    }

    /**
     * An earlier read showed 0.2 LTC received (the partial-payment webhook): a later read of the
     * ended payment that lost the amount is unknown, never nothing.
     *
     * @param array<string, mixed> $lie
     */
    #[DataProvider('lostAmounts')]
    public function testAnEndedPaymentWhoseLaterReadLostTheAmountIsStillUnderpaid(array $lie): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']);
        $this->h->script([Fixtures::ok($partial)]);
        $first = (new IpnProcessor($this->h->gateway(['LTC'])))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now(), 'payment.partially_paid', ['status' => 'PARTIALLY_PAID', 'amountPaid' => 0.2])));
        self::assertTrue($first->ok());

        $this->scriptRepeated(Fixtures::payment('EXPIRED', $lie));
        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
        $this->noPaymentWasCreatedOrCancelled();
        self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $this->h->row()['state'] ?? null);
        $ended = array_values(array_filter($this->notes(), static fn (string $n): bool => str_contains($n, 'Underpaid (Expired')));
        self::assertCount(1, $ended);
        self::assertStringContainsString('Received: ' . Terms::FIGURE_NOT_CONFIRMED . '. Remaining: ' . Terms::FIGURE_NOT_CONFIRMED . '.', $ended[0], 'The note never makes up the lost figure');
    }

    public function testAnEndedPaymentClaimingTheWholeAmountIsUnderReviewWithoutFigures(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0.9, 'amountPaidExact' => '0.9']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_UNDER_REVIEW, $view->label);
        self::assertSame(self::REVIEW_SENTENCE, $view->message);
        self::assertSame([], $view->figures, 'An inflated figure is never printed as a balance');
        self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $this->h->row()['state'] ?? null);
        self::assertSame([], $this->h->billing->applied, 'An ended payment is never paid, whatever it claims');
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testASignedWebhookShowingMoneyHoldsTheInvoiceWhenTheReadBackSaysZero(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);

        $result = (new IpnProcessor($this->h->gateway(['LTC'])))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now(), 'payment.expired', ['status' => 'EXPIRED', 'amountPaid' => 0.2])));

        self::assertTrue($result->ok());
        self::assertSame('Liddie webhook: the Liddie payment for invoice #7 (49.90 USD) received less than the invoice total (Underpaid). The invoice stays unpaid and is flagged for review; the payer is not asked to pay the full total again.', $result->note);
        self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $this->h->row()['state'] ?? null);
        self::assertTrue($gateway->events()->has('liddie:7:received:' . Fixtures::PAYMENT), 'The durable marker is recorded');

        $this->h->script(array_fill(0, 10, ScriptedTransport::edgeChallenge()));
        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);
        $this->assertUnderpaidView($view, []);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testAStoreThatCannotAnswerHasNeverLetsTheEndedPaymentReadAsClean(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->db->execute('DROP TABLE liddie_event');
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']));

        try {
            (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
            self::fail('A store that cannot answer must fail the page, never offer a payment');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }
        $this->noPaymentWasCreatedOrCancelled();
        self::assertSame([], $this->h->billing->applied);
    }

    // Stored state (pre-fix records, no read-back of this request)

    public function testALegacyExpiredPaymentWithAPartialNoteIsUnderpaidOnThePlainLink(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:partial:' . Fixtures::PAYMENT . ':0.2');
        $gateway->events()->remember('liddie:7:expired:' . Fixtures::PAYMENT);
        // The one read lies: a stale zero.
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testMoneyRecordedOnTheLatestPaymentWhoseStateCannotBeReadOffersNothing(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:received:' . Fixtures::PAYMENT);
        $this->h->script([ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge()]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame([], $view->coins);
        self::assertNull($view->checkoutUrl);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testAnEarlierPaymentThatEndedWithMoneyBlocksANewerUnfundedOne(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT_2);
        $gateway->events()->remember('liddie:7:received:' . Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testAReadThatNamesAnotherPaymentIsNeverUsedForTheFigures(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:received:' . Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:expired:' . Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['_id' => Fixtures::PAYMENT_2, 'amountPaid' => 0.4, 'amountPaidExact' => '0.4']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        $this->assertUnderpaidView($view, []);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testAnOpenPartialPaymentIsStillContinuedNeverBlocked(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:received:' . Fixtures::PAYMENT);
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']);
        $this->h->script([Fixtures::ok($partial), Fixtures::ok($partial)]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertTrue($view->resumed, 'The same payment, never a new one');
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']], $view->figures);
        $this->noPaymentWasCreatedOrCancelled();
    }

    /** @param list<string> $coins */
    #[DataProvider('offeredCoins')]
    public function testThePlainLinkOnAnEndedPaymentNeverSeenWithMoneyIsHeldByTheCoreInsteadOfANewPayment(array $coins): void
    {
        $gateway = $this->h->gateway($coins);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        // Nothing recorded locally: the first read of the ended payment is the one that shows money.
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        $this->assertUnderpaidView($view, [['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']]);
        $this->noPaymentWasCreatedOrCancelled();
        self::assertSame([Fixtures::PAYMENT], $gateway->orders()->find('7')?->paymentIds);
        self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $this->h->row()['state'] ?? null);
    }

    public function testAnEndedPaymentWithNothingEverReceivedStillOffersToPayAgain(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::PAY_AGAIN, $view->kind);
        self::assertSame(InvoiceOrderStore::STATE_PENDING, $this->h->row()['state'] ?? null);
    }

    // The scheduled check picks up invoices already sitting on an ended payment with money

    public function testTheScheduledCheckHoldsAnInvoiceWhosePaymentEndedWithMoney(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']))]);

        $report = (new Maintenance($this->h->gateway(['LTC'])))->run();

        self::assertSame(1, $report['checked']);
        self::assertSame(1, $report['held']);
        self::assertSame(0, $report['paid']);
        self::assertSame(InvoiceOrderStore::STATE_ON_HOLD, $this->h->row()['state'] ?? null);
    }

    // The admin page

    public function testTheAdminPageShowsUnderpaidWithTheFigures(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']));
        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        $rows = (new Dashboard($this->h->db))->recent();

        self::assertCount(1, $rows);
        self::assertSame('underpaid', $rows[0]['paymentStatus']);
        self::assertSame(Terms::STATUS_UNDERPAID, $rows[0]['paymentLabel']);
        self::assertTrue($rows[0]['needsReview']);
        self::assertStringContainsString('Requested: 0.5 LTC. Received: 0.2 LTC. Remaining: 0.3 LTC.', $rows[0]['notes'][0]['note']);
        self::assertSame(1, (new Dashboard($this->h->db))->counts()['review']);
    }

    public function testAnUnderpaidHoldOfAnEarlierPaymentWinsOverALaterPaymentsState(): void
    {
        $keys = ['liddie:7:underpaid:' . Fixtures::PAYMENT . ':abcdef0123456789', 'liddie:7:expired:' . Fixtures::PAYMENT_2];

        self::assertSame(CustomerStatus::Underpaid, Dashboard::paymentStatus(7, InvoiceOrderStore::STATE_ON_HOLD, Fixtures::PAYMENT_2, $keys, true));
        self::assertSame(CustomerStatus::Paid, Dashboard::paymentStatus(7, InvoiceOrderStore::STATE_PAID, Fixtures::PAYMENT_2, $keys, true));
        self::assertSame(CustomerStatus::Paid, Dashboard::paymentStatus(7, InvoiceOrderStore::STATE_ON_HOLD, Fixtures::PAYMENT_2, [...$keys, 'liddie:7:paid:' . Fixtures::PAYMENT_2], true));
        self::assertSame(CustomerStatus::Expired, Dashboard::paymentStatus(7, InvoiceOrderStore::STATE_PENDING, Fixtures::PAYMENT_2, ['liddie:17:underpaid:' . Fixtures::PAYMENT . ':x', 'liddie:7:expired:' . Fixtures::PAYMENT_2]), 'Another invoice\'s key never counts');
    }

    // The rendered box

    public function testTheUnderpaidBoxShowsTheStatusWordTheSentenceAndTheFiguresWithoutAPaymentStep(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']));
        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        $html = (new CheckoutRenderer('https://billing.example/library/Payment/Adapter/Liddie/', 'https://billing.example/invoice/banklink/x', '49.90', 'USD', false))->render($view);

        self::assertStringContainsString('<strong class="liddie-status-label">Underpaid</strong>', $html);
        self::assertStringContainsString(self::UNDERPAID_SENTENCE, $html);
        self::assertStringContainsString('<dt>Received</dt><dd>0.2 LTC</dd>', $html);
        self::assertStringContainsString('<dt>Remaining</dt><dd>0.3 LTC</dd>', $html);
        self::assertStringNotContainsString('liddie-continue', $html, 'No Continue to payment');
        self::assertStringNotContainsString('<form', $html, 'No coin picker');
        self::assertStringNotContainsString('order', strtolower(strip_tags((string) preg_replace('#<style>.*?</style>#s', '', $html))), 'Invoice words only');
    }

    // Helpers

    /** @param list<array{0: string, 1: string}> $figures */
    private function assertUnderpaidView(CheckoutView $view, array $figures): void
    {
        self::assertSame(CheckoutView::STATUS, $view->kind, 'No picker, no Continue to payment, no pay-again link');
        self::assertSame(Terms::STATUS_UNDERPAID, $view->label);
        self::assertSame(CustomerMessages::forStatus(CustomerStatus::Underpaid, PayerContext::Invoice), $view->message);
        self::assertSame(self::UNDERPAID_SENTENCE, $view->message);
        self::assertSame('warning', $view->tone);
        self::assertSame([], $view->coins);
        self::assertNull($view->checkoutUrl);
        self::assertSame($figures, $view->figures);
    }

    private function noPaymentWasCreatedOrCancelled(): void
    {
        foreach ($this->h->transport->requests as $request) {
            self::assertSame('GET', $request['method'], 'Nothing is created or cancelled');
        }
    }

    /** @param array<string, mixed> $payment */
    private function scriptRepeated(array $payment, int $times = 6): void
    {
        $this->h->script(array_fill(0, $times, Fixtures::ok($payment)));
    }

    /** @return list<string> */
    private function notes(): array
    {
        return array_map(static fn (array $r): string => Row::str($r['note']), $this->h->db->fetchAll('SELECT note FROM liddie_note WHERE invoice_id = ? ORDER BY id ASC', [Fixtures::INVOICE]));
    }
}
