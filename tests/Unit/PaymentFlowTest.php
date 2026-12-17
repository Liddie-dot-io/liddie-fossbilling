<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Admin\StoreAlerts;
use LiddieFOSSBilling\Checkout\CheckoutFlow;
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Ipn\IpnProcessor;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The checkout and the IPN entry point run the real core and the real SDK client against
 * SQLite, an in-memory FOSSBilling and a scripted transport. Every read-back can lie.
 */
final class PaymentFlowTest extends TestCase
{
    private Harness $h;
    private CheckoutUrls $urls;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->h->billing->add(Fixtures::INVOICE);
        $this->urls = new CheckoutUrls('https://billing.example/ipn.php?gateway_id=3&invoice_id=7&invoice_hash=x&redirect=1', 'https://billing.example/invoice/x');
    }

    // Checkout

    public function testSeveralCoinsShowThePickerWithoutCallingLiddie(): void
    {
        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame(['LTC', 'DOGE'], $view->coins);
        self::assertSame([], $this->h->transport->requests);
    }

    public function testACoinTheMerchantDoesNotOfferIsIgnored(): void
    {
        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, 'BTC', $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame([], $this->h->transport->requests);
    }

    public function testPickingACoinCreatesABoundPaymentAndShowsTheCheckoutLink(): void
    {
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['paymentId' => Fixtures::PAYMENT, 'amountPaid' => 0, 'amountPaidExact' => '0']), 201)]);

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertNotNull($view->checkoutUrl);
        self::assertStringStartsWith('https://', $view->checkoutUrl);
        self::assertSame([Fixtures::PAYMENT], $this->h->gateway()->orders()->find('7')?->paymentIds);

        $request = $this->h->transport->requests[0];
        self::assertSame('POST', $request['method']);
        $body = json_decode((string) $request['body'], true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('fb-7', $body['merchantOrderId'] ?? null);
        self::assertSame('LTC', $body['currency'] ?? null);
        self::assertIsArray($body['metadata'] ?? null);
        self::assertSame(Fixtures::STORE, $body['metadata']['liddie_store'] ?? null);
        self::assertStringNotContainsString(Fixtures::API_KEY, (string) $request['body']);
    }

    public function testBelowMinimumRefusalTellsThePayerTheMinimumAndKeepsTheInvoiceUnpaid(): void
    {
        $this->h->billing->add(8, '3.00');
        $this->h->script([
            ScriptedTransport::json(400, ['ok' => false, 'error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Amount is below the minimum']]),
            Fixtures::minimum('USDT_TRC20', 25),
        ]);

        $view = (new CheckoutFlow($this->h->gateway(['USDT_TRC20', 'LTC'])))->view(8, 'USDT_TRC20', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('warning', $view->tone);
        self::assertSame('This amount is below the minimum for the selected payment method (25.00 USD). Choose another payment method or add items to your order.', $view->message);
        self::assertSame(['USDT_TRC20', 'LTC'], $view->coins, 'The payer can pick another coin');
        self::assertSame([], $this->h->billing->applied);
    }

    public function testACodelessRefusalIsNotBlamedOnTheAmountWhenTheTotalIsAboveTheMinimum(): void
    {
        $this->h->script([
            ScriptedTransport::json(400, ['error' => 'Payment creation failed']),
            Fixtures::minimum('LTC', 5),
        ]);

        $view = (new CheckoutFlow($this->h->gateway()))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertStringNotContainsString('minimum', (string) $view->message);
        self::assertStringNotContainsString('Payment creation failed', (string) $view->message);
    }

    public function testACodelessRefusalInsideTheExchangeRateBandSaysTheAmountMayBeBelowTheMinimum(): void
    {
        $this->h->billing->add(8, '20.00', 'EUR');
        $this->h->script([
            ScriptedTransport::json(400, ['error' => 'Payment creation failed']),
            Fixtures::minimum('USDT_TRC20', 25),
        ]);

        $view = (new CheckoutFlow($this->h->gateway(['USDT_TRC20', 'LTC'])))->view(8, 'USDT_TRC20', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::BELOW_MINIMUM, $view->reason);
        self::assertSame('This amount may be below the minimum for the selected payment method. Choose another payment method or add items to your order.', $view->message);
        self::assertStringNotContainsString('Payment creation failed', (string) $view->message);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testEdgeChallengeOnCreationIsATemporaryMessageWithoutInternals(): void
    {
        $this->h->script([ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge()]);

        $view = (new CheckoutFlow($this->h->gateway()))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('The payment could not be started right now. Please try again in a few minutes.', $view->message);
        self::assertLessThanOrEqual(3, \count($this->h->transport->requests));
        self::assertStringNotContainsString(Fixtures::API_KEY, $this->h->log->dump());
    }

    public function testDisplayCurrencyConflictIsShownAsUnavailableNotAsARawError(): void
    {
        $this->h->script([ScriptedTransport::json(409, ['ok' => false, 'error' => ['code' => 'DISPLAY_CURRENCY_CHANGED', 'message' => 'Display currency is EUR', 'currency' => 'EUR']])]);

        $view = (new CheckoutFlow($this->h->gateway()))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This payment method is not available right now. Please choose another payment method.', $view->message);
    }

    public function testDisplayCurrencyConflictIsRecordedForTheAdminAndClearedByTheNextPaymentInThatCurrency(): void
    {
        $alerts = new StoreAlerts($this->h->db, $this->h->clock);
        $this->h->script([ScriptedTransport::json(409, ['ok' => false, 'error' => ['code' => 'DISPLAY_CURRENCY_CHANGED', 'message' => 'Display currency is EUR', 'currency' => 'EUR']])]);

        (new CheckoutFlow($this->h->gateway()))->view(Fixtures::INVOICE, null, $this->urls);

        $recorded = $alerts->all();
        self::assertCount(1, $recorded);
        self::assertSame(StoreAlerts::KIND_CURRENCY, $recorded[0]['kind']);
        self::assertSame('USD', $recorded[0]['invoiceCurrency']);
        self::assertSame('EUR', $recorded[0]['displayCurrency']);
        self::assertSame(Fixtures::INVOICE, $recorded[0]['invoiceId']);

        // The merchant fixed the display currency: the next USD payment clears the alert.
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['paymentId' => Fixtures::PAYMENT, 'amountPaid' => 0, 'amountPaidExact' => '0']), 201)]);
        $view = (new CheckoutFlow($this->h->gateway()))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertSame([], $alerts->all());
    }

    public function testADisplayCurrencyNamedByAnAttackerShapedAnswerIsNotRecordedVerbatim(): void
    {
        $alerts = new StoreAlerts($this->h->db, $this->h->clock);
        $this->h->script([ScriptedTransport::json(409, ['ok' => false, 'error' => ['code' => 'DISPLAY_CURRENCY_CHANGED', 'currency' => '<script>']])]);

        (new CheckoutFlow($this->h->gateway()))->view(Fixtures::INVOICE, null, $this->urls);

        $recorded = $alerts->all();
        self::assertCount(1, $recorded, $this->h->log->dump());
        self::assertNull($recorded[0]['displayCurrency']);
    }

    public function testBelowMinimumOnANonUsdInvoiceDoesNotQuoteTheUsdFigure(): void
    {
        $this->h->billing->add(8, '3.00', 'EUR');
        $this->h->script([
            ScriptedTransport::json(400, ['ok' => false, 'error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Amount is below the minimum']]),
            Fixtures::minimum('USDT_TRC20', 25),
        ]);

        $view = (new CheckoutFlow($this->h->gateway(['USDT_TRC20', 'LTC'])))->view(8, 'USDT_TRC20', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::BELOW_MINIMUM, $view->reason);
        self::assertSame('This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.', $view->message);
    }

    public function testSwitchingCoinAsksToConfirmAndAPlainGetNeverCancelsTheOpenPayment(): void
    {
        $gateway = $this->h->gateway(['LTC', 'DOGE']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([
            Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
            Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
            Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
        ]);

        $plain = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'DOGE', $this->urls);
        $forged = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'DOGE', $this->urls, str_repeat('0', 32));
        $otherCoinToken = CheckoutFlow::switchToken(Fixtures::hashOf(7), 7, Fixtures::PAYMENT, 'BTC');
        $wrongCoin = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'DOGE', $this->urls, $otherCoinToken);

        foreach ([$plain, $forged, $wrongCoin] as $view) {
            self::assertSame(CheckoutView::CONFIRM_SWITCH, $view->kind);
            self::assertSame('LTC', $view->openCoin);
            self::assertSame('DOGE', $view->selected);
            self::assertSame(CheckoutFlow::switchToken(Fixtures::hashOf(7), 7, Fixtures::PAYMENT, 'DOGE'), $view->switchToken);
            self::assertStringContainsString('do not switch', (string) $view->message);
        }
        foreach ($this->h->transport->requests as $request) {
            self::assertSame('GET', $request['method'], 'Nothing is cancelled or created without the confirm token');
        }
        self::assertSame([Fixtures::PAYMENT], $gateway->orders()->find('7')?->paymentIds);
    }

    public function testTheConfirmLinkCancelsTheUnfundedPaymentAndStartsOneInTheNewCoin(): void
    {
        $gateway = $this->h->gateway(['LTC', 'DOGE']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([
            Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
            Fixtures::ok(Fixtures::payment('CANCELLED', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
            // The core reads the retired payment back, sees it cancelled and creates a new attempt.
            Fixtures::ok(Fixtures::payment('CANCELLED', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
            Fixtures::ok(Fixtures::payment('WAITING', ['currency' => 'DOGE', 'paymentId' => Fixtures::PAYMENT_2, 'amountPaid' => 0, 'amountPaidExact' => '0'], Fixtures::PAYMENT_2), 201),
        ]);
        $token = CheckoutFlow::switchToken(Fixtures::hashOf(7), 7, Fixtures::PAYMENT, 'DOGE');

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'DOGE', $this->urls, $token);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        $methods = array_map(static fn (array $r): string => $r['method'] . ' ' . (string) parse_url($r['url'], PHP_URL_PATH), $this->h->transport->requests);
        self::assertStringStartsWith('GET ', $methods[0]);
        self::assertStringStartsWith('POST ', $methods[1]);
        self::assertStringContainsString(Fixtures::PAYMENT . '/cancel', $methods[1]);
        self::assertStringStartsWith('POST ', $methods[3]);
        self::assertSame(0, $this->h->transport->remaining());
        self::assertSame([Fixtures::PAYMENT, Fixtures::PAYMENT_2], $gateway->orders()->find('7')?->paymentIds);
    }

    public function testAFundedPaymentIsNeverCancelledByACoinSwitch(): void
    {
        $gateway = $this->h->gateway(['LTC', 'DOGE']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([
            Fixtures::ok(Fixtures::payment('CONFIRMING')),
            // The core then reads the open payment back and resumes it instead of creating another.
            Fixtures::ok(Fixtures::payment('CONFIRMING')),
        ]);

        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'DOGE', $this->urls);

        foreach ($this->h->transport->requests as $request) {
            self::assertStringNotContainsString('cancel', strtolower($request['url']));
        }
    }

    // Webhooks through ipn.php

    public function testSignedWebhookPaysTheInvoiceOnceFromTheReadBackEvenWhenReplayed(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED')), Fixtures::ok(Fixtures::payment('FINISHED'))]);
        $ipn = Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now()));

        $first = (new IpnProcessor($this->h->gateway()))->process(41, $ipn);
        $second = (new IpnProcessor($this->h->gateway()))->process(42, $ipn);

        self::assertTrue($first->ok());
        self::assertTrue($second->ok());
        self::assertSame(7, $first->invoiceId);
        self::assertCount(1, $this->h->transport->requests, 'The exact replay is answered without a second read-back');
        self::assertStringContainsString('exact replay', $second->note);
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
        self::assertSame(41, $this->h->billing->applied[0]['transactionId'], 'The payment is recorded on the IPN transaction of the winning request');
        self::assertSame(1, Row::int($this->h->row()['paid_transitions'] ?? 0));
    }

    public function testANewSignedDeliveryOfTheSameEventIsStillReadBack(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED')), Fixtures::ok(Fixtures::payment('FINISHED'))]);

        (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));
        $retry = (new IpnProcessor($this->h->gateway()))->process(42, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now() + 1)));

        self::assertTrue($retry->ok());
        self::assertCount(2, $this->h->transport->requests, 'Only identical signed bytes count as a replay');
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
    }

    public function testOldDeliveryKeysArePrunedAndNoteKeysAreKept(): void
    {
        $events = $this->h->gateway()->events();
        self::assertTrue($events->remember('delivery:' . str_repeat('a', 64)));
        self::assertTrue($events->remember('liddie:7:note'));
        $this->h->clock->now = $this->h->clock->now->add(new \DateInterval('P2D'));
        self::assertTrue($events->remember('delivery:' . str_repeat('b', 64)));

        self::assertSame(1, $events->pruneDeliveries());

        self::assertTrue($events->remember('delivery:' . str_repeat('a', 64)), 'The old delivery key was removed');
        self::assertFalse($events->remember('delivery:' . str_repeat('b', 64)), 'A fresh delivery key is kept');
        self::assertFalse($events->remember('liddie:7:note'), 'Note keys are never pruned');
    }

    public function testSignedSettledWebhookForACancelledInvoiceIsNotCreditedAndIsReported(): void
    {
        $this->attached();
        $this->h->billing->setStatus(Fixtures::INVOICE, \LiddieFOSSBilling\Billing\InvoiceSnapshot::CANCELED);
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED'))]);

        $result = (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));

        self::assertTrue($result->ok());
        self::assertSame([], $this->h->billing->applied, 'Nothing is credited to the client');
        $row = $this->h->row();
        self::assertNotSame('paid', $row['state'] ?? null);
        self::assertSame(1, Row::int($row['needs_review'] ?? 0));
        $notes = implode("\n", array_map(static fn (array $r): string => Row::str($r['note']), $this->h->db->fetchAll('SELECT note FROM liddie_note WHERE invoice_id = 7')));
        self::assertStringNotContainsString('The order is marked as paid', $notes);
        self::assertStringContainsString('no longer awaiting payment', $notes, 'The core reports the settled payment as an orphan');
        self::assertStringContainsString('was not credited', $notes);
    }

    /** @return iterable<string, array{0: string}> */
    public static function forgeries(): iterable
    {
        yield 'wrong secret' => ['secret'];
        yield 'tampered body' => ['body'];
        yield 'stale timestamp' => ['stale'];
        yield 'missing signature' => ['missing'];
    }

    #[DataProvider('forgeries')]
    public function testForgedWebhooksAreRefusedWithoutAnyReadBack(string $kind): void
    {
        $this->attached();
        $timestamp = $kind === 'stale' ? $this->h->now() - 3600 : $this->h->now();
        [$raw, $headers] = Fixtures::webhook($timestamp, 'payment.finished', [], $kind === 'secret' ? str_repeat('ab', 32) : Fixtures::SECRET);
        if ($kind === 'body') {
            $raw = str_replace('"livemode":false', '"livemode":true', $raw);
        }
        if ($kind === 'missing') {
            unset($headers['x-liddie-sig']);
        }

        $result = (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook([$raw, $headers]));

        self::assertSame(401, $result->httpStatus);
        self::assertSame([], $this->h->transport->requests);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testWebhookClaimingFinishedIsNotTrustedWhenTheReadBackIsStillWaiting(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);

        (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));

        self::assertSame(OrderState::Pending, $this->h->gateway()->orders()->find('7')?->state);
        self::assertSame([], $this->h->billing->applied);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function lyingReadBacks(): iterable
    {
        yield 'inflated fiat amount' => [['fiatAmount' => 4990]];
        yield 'wrong fiat currency' => [['fiatCurrency' => 'EUR']];
        yield 'another store' => [['metadata' => ['liddie_store' => Fixtures::OTHER_STORE, 'liddie_order' => '7', 'liddie_platform' => 'fossbilling']]];
        yield 'another invoice reference' => [['merchantOrderId' => 'fb-8']];
        yield 'a different payment id' => [['_id' => Fixtures::PAYMENT_2]];
        yield 'received less than invoiced' => [['amountPaid' => 0.2, 'amountPaidExact' => '0.2']];
    }

    /** @param array<string, mixed> $lie */
    #[DataProvider('lyingReadBacks')]
    public function testFinishedReadBackThatDoesNotMatchTheInvoiceNeverPaysIt(array $lie): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED', $lie))]);

        (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));

        self::assertCount(1, $this->h->transport->requests, 'The lie must have been read back');
        self::assertNotSame(OrderState::Paid, $this->h->gateway()->orders()->find('7')?->state);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testThrowingReadBackAsksLiddieToRetryAndTheRetryPays(): void
    {
        $this->attached();
        $this->h->script([new TransportException('timed out'), Fixtures::ok(Fixtures::payment('FINISHED'))]);
        $ipn = Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now()));

        $first = (new IpnProcessor($this->h->gateway()))->process(41, $ipn);
        $second = (new IpnProcessor($this->h->gateway()))->process(42, $ipn);

        self::assertSame(503, $first->httpStatus);
        self::assertTrue($second->ok());
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
    }

    public function testEdgeChallengeOnTheReadBackIsRetriedLaterAndChangesNothing(): void
    {
        $this->attached();
        $this->h->script([ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge()]);

        $result = (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));

        self::assertSame(503, $result->httpStatus);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testAFossBillingFailureAfterThePaidTransitionIsFinishedByTheRedelivery(): void
    {
        $this->attached();
        $this->h->billing->failNext = 1;
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED')), Fixtures::ok(Fixtures::payment('FINISHED'))]);
        $ipn = Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now()));

        $first = (new IpnProcessor($this->h->gateway()))->process(41, $ipn);
        $second = (new IpnProcessor($this->h->gateway()))->process(42, $ipn);

        self::assertGreaterThanOrEqual(500, $first->httpStatus);
        self::assertTrue($second->ok());
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
        self::assertSame(1, Row::int($this->h->row()['paid_transitions'] ?? 0));
    }

    public function testRepeatDepositOnAPaidInvoiceIsFlaggedForReviewAndNotCreditedAgain(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED'))]);
        (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));

        $child = Fixtures::payment('FINISHED', ['parentPaymentId' => Fixtures::PAYMENT, 'isRepeatDeposit' => true], Fixtures::PAYMENT_2);
        $this->h->script([Fixtures::ok($child), Fixtures::ok(Fixtures::payment('FINISHED'))]);
        $webhook = Fixtures::webhook($this->h->now(), 'payment.repeat_deposit_processed', ['parentPaymentId' => Fixtures::PAYMENT], Fixtures::SECRET, Fixtures::PAYMENT_2);
        $result = (new IpnProcessor($this->h->gateway()))->process(43, Fixtures::ipnFromWebhook($webhook));

        self::assertLessThan(500, $result->httpStatus);
        self::assertSame(7, $result->invoiceId, 'The child payment is traced to the invoice through its parent');
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
        self::assertSame(Fixtures::PAYMENT, $this->h->row()['paid_by_payment_id'] ?? null);
    }

    // The payer coming back from the hosted checkout

    public function testReturnWithTheRightHashReadsBackAndPaysOnce(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED')), Fixtures::ok(Fixtures::payment('FINISHED'))]);
        $ipn = Fixtures::ipnFromReturn('7', Fixtures::hashOf(7));

        $first = (new IpnProcessor($this->h->gateway()))->process(41, $ipn);
        $second = (new IpnProcessor($this->h->gateway()))->process(42, $ipn);

        self::assertTrue($first->ok());
        self::assertTrue($second->ok());
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
    }

    public function testRepeatedReturnsWithinTheCooldownReadThePaymentBackOnce(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);
        $ipn = Fixtures::ipnFromReturn('7', Fixtures::hashOf(7));

        for ($i = 0; $i < 12; $i++) {
            self::assertTrue((new IpnProcessor($this->h->gateway()))->process(50 + $i, $ipn)->ok());
        }
        self::assertCount(1, $this->h->transport->requests, 'A burst of returns spends one API request');

        // After the cooldown the next return reads it back again.
        $this->h->clock->now = $this->h->clock->now->modify("+" . IpnProcessor::RETURN_COOLDOWN_SECONDS . " seconds");
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED'))]);
        (new IpnProcessor($this->h->gateway()))->process(70, $ipn);
        self::assertCount(1, $this->h->transport->requests);
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
    }

    public function testAReturnForAnInvoiceWithoutAPaymentSaysSoAndReadsNothing(): void
    {
        $result = (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromReturn('7', Fixtures::hashOf(7)));

        self::assertTrue($result->ok());
        self::assertStringContainsString('no Liddie payment', $result->note);
        self::assertStringNotContainsString('read back from Liddie', $result->note);
        self::assertSame([], $this->h->transport->requests);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int}> */
    public static function badReturns(): iterable
    {
        yield 'wrong hash' => ['7', 'not-the-hash', 403];
        yield 'hash of another invoice' => ['7', Fixtures::hashOf(8), 403];
        yield 'empty hash' => ['7', '', 400];
        yield 'injected id' => ['7 OR 1=1', Fixtures::hashOf(7), 400];
        yield 'unknown invoice' => ['99', Fixtures::hashOf(99), 403];
    }

    #[DataProvider('badReturns')]
    public function testReturnWithoutTheInvoiceHashChangesNothing(string $invoiceId, string $hash, int $status): void
    {
        $this->attached();

        $result = (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromReturn($invoiceId, $hash));

        self::assertSame($status, $result->httpStatus);
        self::assertSame([], $this->h->transport->requests);
        self::assertSame([], $this->h->billing->applied);
    }

    public function testAnythingElseReachingTheGatewayIsRefused(): void
    {
        $result = (new IpnProcessor($this->h->gateway()))->process(41, ['get' => ['gateway_id' => '3'], 'post' => [], 'server' => [], 'http_raw_post_data' => '']);

        self::assertSame(400, $result->httpStatus);
        self::assertSame([], $this->h->transport->requests);
    }

    public function testHeadersAreRebuiltFromTheStoredServerCopy(): void
    {
        self::assertSame(
            ['x-liddie-sig' => 'abc', 'content-type' => 'application/json'],
            IpnProcessor::headers(['HTTP_X_LIDDIE_SIG' => 'abc', 'CONTENT_TYPE' => 'application/json', 'REQUEST_METHOD' => 'POST', 'HTTP_BROKEN' => ['x']]),
        );
        self::assertSame([], IpnProcessor::headers('nope'));
    }

    public function testNoKeyOrSecretEverReachesTheLog(): void
    {
        $this->attached();
        $this->h->script([Fixtures::ok(Fixtures::payment('FINISHED'))]);
        (new IpnProcessor($this->h->gateway()))->process(41, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now())));
        (new IpnProcessor($this->h->gateway()))->process(42, Fixtures::ipnFromWebhook(Fixtures::webhook($this->h->now(), 'payment.finished', [], str_repeat('cd', 32))));

        $log = $this->h->log->dump();
        self::assertStringNotContainsString(Fixtures::API_KEY, $log);
        self::assertStringNotContainsString(Fixtures::SECRET, $log);
    }

    private function attached(): void
    {
        $this->h->gateway()->orders()->attachPayment('7', Fixtures::PAYMENT);
    }
}
