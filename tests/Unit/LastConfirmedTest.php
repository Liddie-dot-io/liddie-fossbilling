<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CheckoutFlow;
use LiddieFOSSBilling\Checkout\CheckoutRenderer;
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Db\PdoDatabase;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumHint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Core 0.3.1 adoption: the invoice store keeps the last confirmed state of the latest Liddie
 * payment (StoresPaymentSnapshots), and when Liddie cannot be read on the return the payment
 * page shows the STORED state (ReturnView::$readFailed) with the last-confirmed notice and
 * figures, never "being confirmed" for a payment that ended and never a payment step. Every
 * failing read below is modelled as a throwing source (edge challenge, a store that throws).
 * Also: the merged partially-paid block and the below-minimum figure.
 */
final class LastConfirmedTest extends TestCase
{
    private const CONFIRMING = 'Your payment is being confirmed on the network. This page will update when it is complete.';

    private Harness $h;
    private CheckoutUrls $urls;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->h->billing->add(Fixtures::INVOICE);
        $this->urls = new CheckoutUrls('https://billing.example/invoice/banklink/x?liddie_return=1', 'https://billing.example/invoice/x');
    }

    // The snapshot store

    public function testTheInvoiceStoreKeepsOneSnapshotTextPerInvoice(): void
    {
        $orders = $this->h->gateway()->orders();

        self::assertNull($orders->loadLiddieSnapshot('7'));
        $orders->saveLiddieSnapshot('7', '{"v":1}');
        self::assertSame('{"v":1}', $orders->loadLiddieSnapshot('7'));
        $orders->saveLiddieSnapshot('7', '{"v":2}');
        self::assertSame('{"v":2}', $orders->loadLiddieSnapshot('7'), 'The last write wins');
        self::assertNull($orders->loadLiddieSnapshot('8'));
        self::assertNull($orders->loadLiddieSnapshot('7 OR 1=1'), 'Not an invoice id');
    }

    public function testAnOversizedSnapshotIsRefusedAndNothingIsWritten(): void
    {
        $orders = $this->h->gateway()->orders();
        $orders->saveLiddieSnapshot('7', '{"v":1}');

        try {
            $orders->saveLiddieSnapshot('7', str_repeat('x', PaymentSnapshot::MAX_JSON_BYTES + 1));
            self::fail('An oversized text is refused');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame('{"v":1}', $orders->loadLiddieSnapshot('7'));
    }

    public function testAnExistingInstallGetsTheSnapshotColumn(): void
    {
        $db = new PdoDatabase(new \PDO('sqlite::memory:'));
        foreach (Schema::statements('sqlite') as $sql) {
            $db->execute($sql);
        }
        Schema::ensure($db);

        $columns = array_map(static fn (array $r): mixed => $r['name'] ?? null, $db->fetchAll('PRAGMA table_info(liddie_invoice)'));
        self::assertContains('liddie_snapshot', $columns);
    }

    public function testTheCoreRecordsTheLastConfirmedFiguresWhenThePayerReturns(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']))));

        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        $snapshot = $gateway->core()->lastConfirmedPayment('7');
        self::assertNotNull($snapshot);
        self::assertSame(Fixtures::PAYMENT, $snapshot->paymentId);
        self::assertSame(CustomerStatus::PartiallyPaid, $snapshot->status);
        self::assertSame(['requested' => '0.6 LTC', 'received' => '0.2 LTC', 'remaining' => '0.4 LTC'], $snapshot->figures());
    }

    // A failed read on the return

    /** @return iterable<string, array{0: string, 1: list<string>, 2: string, 3: string}> */
    public static function endedPayments(): iterable
    {
        yield 'expired' => ['EXPIRED', ['DOGE', 'LTC'], Terms::STATUS_EXPIRED, CustomerMessages::STATUS_EXPIRED_CHECK_AGAIN];
        yield 'expired, one coin' => ['EXPIRED', ['LTC'], Terms::STATUS_EXPIRED, CustomerMessages::STATUS_EXPIRED_CHECK_AGAIN];
        yield 'cancelled' => ['CANCELLED', ['DOGE', 'LTC'], Terms::STATUS_CANCELLED, CustomerMessages::STATUS_CANCELLED_CHECK_AGAIN];
    }

    /** @param list<string> $coins */
    #[DataProvider('endedPayments')]
    public function testAFailedReadOfACleanlyEndedPaymentShowsItsStoredStateWithoutAPaymentStep(string $status, array $coins, string $label, string $sentence): void
    {
        $gateway = $this->h->gateway($coins);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment($status, ['amountPaid' => 0, 'amountPaidExact' => '0']))));
        $first = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
        self::assertContains($first->kind, [CheckoutView::CHOOSE, CheckoutView::PAY_AGAIN], 'The live read offers to pay again');

        $view = $this->failedReturn($gateway);

        self::assertSame(CheckoutView::STATUS, $view->kind, 'No picker, no pay-again link after a failed read');
        self::assertSame($label, $view->label);
        self::assertSame($sentence, $view->message, 'No "You can pay the invoice again" without a payment step');
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertSame([], $view->coins);
        self::assertNull($view->checkoutUrl);
        $this->nothingWasCreatedOrCancelled();
    }

    public function testAFailedReadOfAnInvoiceHeldUnderpaidShowsUnderpaidWithTheLastConfirmedFigures(): void
    {
        $gateway = $this->holdUnderpaid(['DOGE', 'LTC']);

        $view = $this->failedReturn($gateway);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_UNDERPAID, $view->label);
        self::assertSame(CustomerMessages::STATUS_UNDERPAID_INVOICE, $view->message);
        self::assertNotSame(self::CONFIRMING, $view->message, 'Never "being confirmed" for a payment that ended');
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']], $view->figures);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertSame('warning', $view->tone);
        self::assertNull($view->checkoutUrl);
        $this->nothingWasCreatedOrCancelled();

        $html = $this->render($view);
        self::assertStringContainsString('<dt>Received</dt><dd>0.2 LTC</dd>', $html);
        self::assertStringContainsString('<p class="liddie-last-confirmed">' . CustomerMessages::STATUS_LAST_CONFIRMED . '</p>', $html);
        self::assertStringNotContainsString('liddie-continue', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testAHoldWithoutASnapshotStillReadsUnderpaidNeverTheGenericUnderReview(): void
    {
        $gateway = $this->holdUnderpaid(['LTC']);
        // An invoice held before 0.2.2 has no snapshot: the core alone would say Under review.
        $this->h->db->execute('UPDATE liddie_invoice SET liddie_snapshot = NULL WHERE invoice_id = ?', [Fixtures::INVOICE]);

        $view = $this->failedReturn($gateway);

        self::assertSame(Terms::STATUS_UNDERPAID, $view->label);
        self::assertSame(CustomerMessages::STATUS_UNDERPAID_INVOICE, $view->message);
        self::assertSame([], $view->figures, 'No coin is known without the read or the snapshot: no figures, never a guess');
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
    }

    public function testASnapshotStoreThatThrowsStillShowsTheStoredUnderpaid(): void
    {
        $gateway = $this->holdUnderpaid(['LTC']);
        $this->h->db->execute('ALTER TABLE liddie_invoice DROP COLUMN liddie_snapshot');

        $view = $this->failedReturn($gateway);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_UNDERPAID, $view->label);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertNull($view->checkoutUrl);
    }

    public function testAFailedReadOfAGenuineReviewHoldStaysUnderReviewWithoutFigures(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        // An ended payment claiming the whole amount: held for review, not Underpaid.
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0.9, 'amountPaidExact' => '0.9']))));
        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        $view = $this->failedReturn($gateway);

        self::assertSame(Terms::STATUS_UNDER_REVIEW, $view->label);
        self::assertSame(CustomerMessages::STATUS_UNDER_REVIEW_INVOICE, $view->message);
        self::assertSame([], $view->figures);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
    }

    public function testAFailedReadOfAPaymentStillOpenSaysConfirmingWithTheNoticeAndNoPaymentStep(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);

        $view = $this->failedReturn($gateway);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_CONFIRMING, $view->label);
        self::assertSame(self::CONFIRMING, $view->message);
        self::assertSame('info', $view->tone);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertSame([], $view->coins);
        self::assertNull($view->checkoutUrl);
        $this->nothingWasCreatedOrCancelled();
    }

    public function testATransportThatThrowsIsAFailedReadToo(): void
    {
        $gateway = $this->holdUnderpaid(['LTC']);
        $this->h->clock->advance(60);
        $this->h->script(array_fill(0, 10, new \LiddieFOSSBilling\Vendor\Liddie\Http\TransportException('connection reset')));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(Terms::STATUS_UNDERPAID, $view->label);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']], $view->figures);
    }

    /** @return iterable<string, array{0: array{0: int, 1: string}}> */
    public static function readsWithoutAPayment(): iterable
    {
        yield 'not found' => [ScriptedTransport::json(404, ['ok' => false, 'error' => ['code' => 'PAYMENT_NOT_FOUND', 'message' => 'Payment not found']])];
        yield 'edge challenge' => [ScriptedTransport::edgeChallenge()];
        yield 'server error' => [ScriptedTransport::json(503, ['ok' => false, 'error' => ['code' => 'UNAVAILABLE', 'message' => 'x']])];
    }

    /** @param array{0: int, 1: string} $answer */
    #[DataProvider('readsWithoutAPayment')]
    public function testAReturnThatReadsNoPaymentNeverSaysConfirmingForAHeldInvoice(array $answer): void
    {
        $gateway = $this->holdUnderpaid(['LTC']);
        $this->h->clock->advance(60);
        $this->h->script(array_fill(0, 10, $answer));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_UNDERPAID, $view->label);
        self::assertNotSame(self::CONFIRMING, $view->message);
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.3 LTC']], $view->figures);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        $this->nothingWasCreatedOrCancelled();
    }

    public function testAReturnThatReadsNoPaymentShowsAStoredExpiryWithoutAPaymentStep(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']))));
        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
        $this->h->clock->advance(60);
        $this->h->script(array_fill(0, 10, ScriptedTransport::json(404, ['ok' => false, 'error' => ['code' => 'PAYMENT_NOT_FOUND', 'message' => 'Payment not found']])));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_EXPIRED, $view->label);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertSame([], $view->coins);
    }

    // The partially paid block

    public function testAPartiallyPaidPaymentIsOneBlockWithTheFiguresAndContinue(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']))));

        $html = $this->render((new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true));

        self::assertSame(1, substr_count($html, 'class="alert '), 'One message block');
        self::assertStringNotContainsString('has already started', $html, 'No second, near-duplicate sentence');
        self::assertMatchesRegularExpression('#<div class="alert alert-warning liddie-message liddie-notice liddie-partial" role="status"><p class="liddie-partial-text">Part of your payment was received[^<]*</p><dl class="liddie-figures"><div><dt>Received</dt><dd>0\.2 LTC</dd></div><div><dt>Remaining</dt><dd>0\.4 LTC</dd></div></dl><div class="liddie-partial-pay">.*?<a class="btn btn-primary liddie-continue" rel="noopener noreferrer" href="https://[^"]+">Continue to payment</a></div></div></div>#', $html);
        self::assertSame(1, substr_count($html, 'liddie-continue'));
        self::assertStringNotContainsString('<script>', $html, 'Never redirected automatically');
    }

    // The below-minimum figure

    public function testEveryCoinBelowItsMinimumQuotesTheLowestFigure(): void
    {
        $this->h->billing->add(8, '3.00', 'USD');

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'USDT_POLYGON', 'BTC'])))->view(8, null, $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This amount is below the minimum to pay with crypto (minimum 5.00 USD). Please choose another payment method.', $view->message);
        self::assertSame([], $this->h->transport->requests);
    }

    public function testACoinAskedForWhileEveryCoinIsBelowQuotesThatCoinsFigure(): void
    {
        $this->h->billing->add(8, '3.00', 'USD');

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'USDT_POLYGON', 'BTC'])))->view(8, 'BTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 25.00 USD). Please choose another payment method.', $view->message);
        self::assertSame([], $this->h->transport->requests);
    }

    public function testACoinNotOfferedIsNeverQuotedEvenWhenAskedFor(): void
    {
        $this->h->billing->add(8, '3.00', 'USD');

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'USDT_POLYGON'])))->view(8, 'BTC', $this->urls);

        self::assertSame('This amount is below the minimum to pay with crypto (minimum 5.00 USD). Please choose another payment method.', $view->message);
    }

    public function testTheLowestFigureIsNeverHigherThanAMinimumTheCoreKnows(): void
    {
        $lowest = new \ReflectionMethod(CheckoutFlow::class, 'lowest');
        $below = static fn (?string $amount, ?string $ticker = 'LTC'): MinimumHint => new MinimumHint($ticker, MinimumCheck::BELOW, $amount, 'EUR', null);
        $met = new MinimumHint(null, MinimumCheck::MET, '2.00', 'EUR', null);

        self::assertSame(['4.60', 'EUR'], $lowest->invoke(null, ['LTC' => $below('4.60'), 'BTC' => $below('23.00', 'BTC')]));
        self::assertSame(['4.60', 'EUR'], $lowest->invoke(null, ['LTC' => $below('4.60'), 'BTC' => $below('23.00', 'BTC')], $below('1.00', null)), 'Every coin has a figure: the any-coin figure is not needed');
        self::assertSame(['5.10', 'EUR'], $lowest->invoke(null, ['LTC' => $below(null), 'BTC' => $below('23.00', 'BTC')], $below('5.10', null)), 'A coin without a figure: the any-coin figure caps the quote');
        self::assertSame(['23.00', 'EUR'], $lowest->invoke(null, ['LTC' => $below(null), 'BTC' => $below('23.00', 'BTC')], $met), 'An any-coin figure the total meets is never quoted');
        self::assertSame(['23.00', 'EUR'], $lowest->invoke(null, ['LTC' => $below(null), 'BTC' => $below('23.00', 'BTC')], null), 'The figure Liddie stated is quoted when it is the only one');
        self::assertSame([null, null], $lowest->invoke(null, ['LTC' => $below(null), 'BTC' => $below(null, 'BTC')], $below(null, null)), 'No figure at all: the honest sentence');
    }

    // Helpers

    /** @param list<string> $coins */
    private function holdUnderpaid(array $coins): \LiddieFOSSBilling\LiddieGateway
    {
        $gateway = $this->h->gateway($coins);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0.2, 'amountPaidExact' => '0.2']))));
        $held = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
        self::assertSame(Terms::STATUS_UNDERPAID, $held->label);
        self::assertNull($held->note, 'A live read is not the last confirmed notice');

        return $gateway;
    }

    /** The payer returns after the read-back cooldown and Liddie answers only with an edge challenge. */
    public function testAFailedReadOfAPartPaymentStaysPartiallyPaidWithItsFiguresAndNoPaymentStep(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script(array_fill(0, 6, Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']))));
        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        $view = $this->failedReturn($gateway);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame(Terms::STATUS_PARTIALLY_PAID, $view->label, 'A stored part payment is never Confirming nor Under review');
        self::assertSame(CustomerMessages::STATUS_PARTIALLY_PAID_CHECK_AGAIN_INVOICE, $view->message, 'No "Return to the payment page" without a payment step');
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertNull($view->checkoutUrl);
        self::assertNotSame([], $view->figures);
        $this->nothingWasCreatedOrCancelled();
    }

    private function failedReturn(\LiddieFOSSBilling\LiddieGateway $gateway): CheckoutView
    {
        $this->h->clock->advance(60);
        $this->h->script(array_fill(0, 10, ScriptedTransport::edgeChallenge()));

        return (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
    }

    private function render(CheckoutView $view): string
    {
        return (new CheckoutRenderer('https://billing.example/library/Payment/Adapter/Liddie/', 'https://billing.example/invoice/banklink/x', '49.90', 'USD', true))->render($view);
    }

    private function nothingWasCreatedOrCancelled(): void
    {
        foreach ($this->h->transport->requests as $request) {
            self::assertSame('GET', $request['method'], 'Nothing is created or cancelled');
        }
    }
}
