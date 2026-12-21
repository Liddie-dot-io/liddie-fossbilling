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
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentBinding;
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

    public function testAPaidInvoiceSaysItIsPaidAndNeverOffersThePickerOrCallsLiddie(): void
    {
        $this->h->billing->setStatus(Fixtures::INVOICE, \LiddieFOSSBilling\Billing\InvoiceSnapshot::PAID);

        foreach ([null, 'LTC', 'DOGE'] as $coin) {
            $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, $coin, $this->urls);

            self::assertSame(CheckoutView::STATUS, $view->kind, (string) $coin);
            self::assertSame('success', $view->tone);
            self::assertSame('Thank you. Your payment was received and your invoice is paid.', $view->message);
            self::assertSame('Paid', $view->label, 'The status heading, as on every other status view');
            self::assertSame([], $view->coins, 'No picker on a paid invoice');
        }
        self::assertSame([], $this->h->transport->requests);
    }

    public function testAnInvoiceLiddiePaidButFossBillingIsStillApplyingSaysItIsBeingConfirmed(): void
    {
        $this->attached();
        $this->h->db->execute('UPDATE liddie_invoice SET state = ?, paid_by_payment_id = ?, fulfilment = ? WHERE invoice_id = ?', ['paid', Fixtures::PAYMENT, 'due', Fixtures::INVOICE]);

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, 'DOGE', $this->urls);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame([], $view->coins);
        self::assertSame([], $this->h->transport->requests, 'No second payment for an invoice Liddie already paid');
    }

    /** @return iterable<string, array{0: string}> */
    public static function closedStatuses(): iterable
    {
        yield 'cancelled' => [\LiddieFOSSBilling\Billing\InvoiceSnapshot::CANCELED];
        yield 'refunded' => [\LiddieFOSSBilling\Billing\InvoiceSnapshot::REFUNDED];
    }

    #[DataProvider('closedStatuses')]
    public function testACancelledOrRefundedInvoiceCannotBePaidAndShowsNoPicker(string $status): void
    {
        $this->h->billing->setStatus(Fixtures::INVOICE, $status);

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::ORDER_NOT_PAYABLE, $view->reason);
        self::assertSame('This invoice cannot be paid. Please contact support.', $view->message);
        self::assertSame([], $view->coins);
        self::assertSame([], $this->h->transport->requests);
    }

    public function testWithoutTheLiddieModuleNoPaymentIsStarted(): void
    {
        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(Fixtures::INVOICE, 'LTC', $this->urls, null, false);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::NOT_CONFIGURED, $view->reason);
        self::assertSame('This payment method is not available right now. Please choose another payment method.', $view->message);
        self::assertSame([], $view->coins);
        self::assertSame([], $this->h->transport->requests);
        self::assertStringContainsString('the Liddie module is not active', $this->h->log->dump());
    }

    public function testAPartialPaymentWritesOneAdminNoteInTheRequestedReceivedRemainingWords(): void
    {
        $gateway = $this->h->gateway(['LTC', 'DOGE']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.47966144, 'amountExact' => '0.47966144', 'amountPaid' => 0.23983072, 'amountPaidExact' => '0.23983072']);
        $this->h->script([Fixtures::ok($partial), Fixtures::ok($partial)]);

        // The return path reads the payment back and applies it (the core writes the note once).
        $gateway->core()->returnHandler()->handle('7');
        $gateway->core()->returnHandler()->handle('7');

        $notes = array_map(static fn (array $r): string => \LiddieFOSSBilling\Db\Row::str($r['note']), $this->h->db->fetchAll('SELECT note FROM liddie_note WHERE invoice_id = 7'));
        self::assertSame(['Liddie payment ' . Fixtures::PAYMENT . ' status: Partially paid. Requested: 0.47966144 LTC. Received: 0.23983072 LTC. Remaining: 0.23983072 LTC. The payer can still send the remaining amount.'], $notes);
    }

    public function testAResumedPartialPaymentShowsWhatWasReceivedAndWhatIsDue(): void
    {
        $gateway = $this->h->gateway(['LTC', 'DOGE']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:partial:' . Fixtures::PAYMENT . ':0.30817393');
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.61634786, 'amountExact' => '0.61634786', 'amountPaid' => 0.30817393, 'amountPaidExact' => '0.30817393']);
        $this->h->script([Fixtures::ok($partial), Fixtures::ok($partial)]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertTrue($view->resumed);
        self::assertSame(0, $this->h->transport->remaining(), 'The switch check read is reused: no third read-back');
        self::assertSame('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.', $view->notice);
        self::assertSame([['Received', '0.30817393 LTC'], ['Remaining', '0.30817393 LTC']], $view->figures);
    }

    /**
     * FB-V2-02: a partially paid invoice opened from the plain invoice link (no coin in the
     * URL) showed a fresh coin picker with no notice. It must continue the existing payment
     * and say what was received and what remains.
     */
    public function testAPartiallyPaidInvoiceOpenedFromThePlainLinkContinuesItsPaymentWithTheRemainingAmount(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC', 'BTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.61634786, 'amountExact' => '0.61634786', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']);
        $this->h->script([Fixtures::ok($partial), Fixtures::ok($partial)]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind, 'No fresh picker for an invoice whose payment already received money');
        self::assertTrue($view->resumed);
        self::assertSame('LTC', $view->selected);
        self::assertSame('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.', $view->notice);
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.41634786 LTC']], $view->figures);
        self::assertNotNull($view->checkoutUrl);
        self::assertSame([Fixtures::PAYMENT], $gateway->orders()->find('7')?->paymentIds, 'No second payment');
        foreach ($this->h->transport->requests as $request) {
            self::assertSame('GET', $request['method'], 'Nothing is created or cancelled');
        }
    }

    public function testAnUnfundedOpenPaymentStillLetsThePayerPickACoinFromThePlainLink(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame('LTC', $view->selected, 'The open payment\'s coin is preselected');
    }

    public function testAPlainLinkWhoseReadBackFailsShowsTheLastConfirmedViewUntilAReadSucceeds(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge()]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        // The core reads the latest payment before starting one: a picker would only lead to a refusal.
        self::assertSame(CheckoutView::STATUS, $view->kind, 'No picker that leads nowhere');
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        self::assertSame([], $view->coins);
        $this->noPaymentWasCreatedOrCancelled();

        // The plain link has no cooldown: the next load reads again and the picker comes back.
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);
        self::assertSame(CheckoutView::CHOOSE, (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls)->kind);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function lyingPartialReadBacks(): iterable
    {
        yield 'another coin, odd amounts' => [['currency' => 'DOGE', 'amountExact' => '-1', 'amount' => 'x', 'amountPaid' => null, 'amountPaidExact' => null]];
        yield 'requested amount above the display cap (13 integer digits)' => [['amount' => 1, 'amountExact' => '1234567890123.5', 'amountPaid' => 0.3, 'amountPaidExact' => '0.3']];
        yield 'received amount above the display cap (19 decimals)' => [['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.3, 'amountPaidExact' => '0.3000000000000000001']];
        yield 'received more than requested' => [['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.9, 'amountPaidExact' => '0.9']];
    }

    /**
     * The payment step reads the payment once (the core's read, reused through the recorder),
     * so a lie in that one read is what the page sees: it shows only the amount the webhook
     * recorded, never a wrong or unbounded figure.
     *
     * @param array<string, mixed> $lie
     */
    #[DataProvider('lyingPartialReadBacks')]
    public function testAPartialPaymentWhoseReadBackLiesShowsOnlyTheRecordedAmount(array $lie): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:partial:' . Fixtures::PAYMENT . ':0.3');
        // Two reads: money was recorded for this payment, so the page first checks that it is
        // still open (an ended one is never replaced by a new full-total payment), then the core
        // reuses it; the notice reuses those reads instead of a third.
        $this->h->script([Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', $lie)), Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', $lie))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertSame('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.', $view->notice);
        self::assertSame([['Received', '0.3 LTC']], $view->figures);
        self::assertCount(2, $this->h->transport->requests, 'The page reads the payment at most twice (its open check, the core\'s reuse), never a third time for the notice');
    }

    public function testAPartialFigureAtTheDisplayCapIsShownExactly(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', ['amount' => 1, 'amountExact' => '999999999999.000000000000000001', 'amountPaid' => 0.5, 'amountPaidExact' => '0.5']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.', $view->notice);
        self::assertSame([['Received', '0.5 LTC'], ['Remaining', '999999999998.500000000000000001 LTC']], $view->figures, '12 integer digits and 18 decimals, subtracted exactly');
    }

    public function testANewPaymentAfterAnExpiredOneTellsThePayerNotToUseTheOldAddress(): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([
            Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0'])),
            Fixtures::ok(Fixtures::payment('WAITING', ['paymentId' => Fixtures::PAYMENT_2, 'amountPaid' => 0, 'amountPaidExact' => '0'], Fixtures::PAYMENT_2), 201),
        ]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertFalse($view->resumed);
        self::assertSame('Your previous payment for this invoice is no longer open (it expired or was cancelled), so a new payment was started. Do not send funds to the address of the previous payment.', $view->notice);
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

    public function testACoinCertainlyBelowItsPublishedMinimumIsRefusedWithoutAnyRequest(): void
    {
        $this->h->billing->add(8, '10.00');

        $view = (new CheckoutFlow($this->h->gateway(['USDT_TRC20', 'LTC'])))->view(8, 'USDT_TRC20', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::BELOW_MINIMUM, $view->reason);
        self::assertSame('warning', $view->tone);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 25.00 USD). Please choose another payment method.', $view->message, 'A USD invoice is compared exactly with the USD list');
        self::assertSame(['USDT_TRC20', 'LTC'], $view->coins, 'The payer can pick another coin');
        self::assertSame(['USDT_TRC20'], $view->blocked);
        self::assertSame([], $this->h->transport->requests, 'No payment request for a total that is certainly too small');
        self::assertSame([], $this->h->billing->applied);
    }

    /**
     * Core 802131a: on a cold cache a EUR invoice knows no EUR figure. A disabled coin is quoted
     * with Liddie's own USD minimum ("Minimum 25.00 USD"), never a figure converted at a guessed
     * rate; a coin that is only possibly below shows no figure.
     */
    public function testOnAFreshCacheAEuroInvoiceDisablesWhatTheRateBandProvesAndQuotesLiddiesUsdFigure(): void
    {
        $this->h->billing->add(8, '10.00', 'EUR');

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'USDT_TRC20', 'LTC', 'ETH'])))->view(8, null, $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame(['BTC', 'USDT_TRC20'], $view->blocked, '10 EUR is under 25 USD / 1.6 = 15.63 EUR: certainly below');
        foreach ($view->minimums as $ticker => $hint) {
            self::assertSame('EUR', $hint->currency, $ticker);
            self::assertNull($hint->amount, 'No EUR figure is known before Liddie stated one, and none is converted: ' . $ticker);
        }
        self::assertSame(['amount' => '25.00', 'currency' => 'USD'], $view->minimums['BTC']->quote());
        self::assertNull($view->minimums['ETH']->quote(), 'A coin that is not disabled is never quoted in USD');
        self::assertFalse($view->minimums['ETH']->isDisabled(), '10 EUR may reach 10 USD: never disabled on a guess');
        $html = (new \LiddieFOSSBilling\Checkout\CheckoutRenderer('https://b.example/', 'https://b.example/p', '10.00', 'EUR', false))->render($view);
        self::assertSame(2, substr_count($html, '>Minimum 25.00 USD<'), 'Both disabled coins name the minimum Liddie published');
        self::assertStringNotContainsString('Minimum 10.00 USD', $html, 'ETH is not disabled: no USD line under it');
        self::assertSame([], $this->h->transport->requests);
    }

    /**
     * Core eac219c: min-orders?fiat=EUR states the exact floor in EUR (BTC 23.00, ETH 9.20, LTC
     * 4.60 for 25/10/5 USD). It replaces the rate band: below it the coin is disabled and quoted
     * with that EUR figure (never USD), at it the coin is offered.
     */
    public function testTheEuroFloorLiddieStatesDisablesAndQuotesInEuroExactly(): void
    {
        $this->h->seedMinimums(['BTC' => '25', 'ETH' => '10', 'LTC' => '5'], ['BTC' => '23', 'ETH' => '9.2', 'LTC' => '4.6']);
        $this->h->billing->add(8, '10.00', 'EUR');

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'ETH', 'LTC'])))->view(8, null, $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame(['BTC'], $view->blocked, '10.00 EUR meets ETH 9.20 and LTC 4.60, not BTC 23.00');
        self::assertSame(['amount' => '23.00', 'currency' => 'EUR'], $view->minimums['BTC']->quote());
        $html = (new \LiddieFOSSBilling\Checkout\CheckoutRenderer('https://b.example/', 'https://b.example/p', '10.00', 'EUR', false))->render($view);
        self::assertSame(1, substr_count($html, '>Minimum 23.00 EUR<'));
        self::assertStringNotContainsString(' USD<', $html, 'Never the USD figure on a EUR invoice once Liddie states the EUR one');

        $forced = (new CheckoutFlow($this->h->gateway(['BTC', 'ETH', 'LTC'])))->view(8, 'BTC', $this->urls);
        self::assertSame(CheckoutView::REFUSED, $forced->kind);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 23.00 EUR). Please choose another payment method.', $forced->message);
        self::assertSame([], $this->h->transport->requests, 'Refused locally, no payment request');

        $this->h->billing->add(9, '23.00', 'EUR');
        $atFloor = (new CheckoutFlow($this->h->gateway(['BTC', 'ETH', 'LTC'])))->view(9, null, $this->urls);
        self::assertSame([], $atFloor->blocked, 'A total of exactly the stated floor passes');
    }

    public function testACoinAskedForOnAColdEuroCacheQuotesLiddiesUsdMinimum(): void
    {
        $this->h->billing->add(8, '10.00', 'EUR');

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'USDT_TRC20', 'LTC'])))->view(8, 'BTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::BELOW_MINIMUM, $view->reason);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 25.00 USD). Please choose another payment method.', $view->message);
        self::assertSame(['BTC', 'USDT_TRC20', 'LTC'], $view->coins);
        self::assertSame([], $this->h->transport->requests, 'Refused locally, without a payment request');
    }

    public function testEveryCoinAskedForOnAColdEuroCacheQuotesThatCoinsUsdMinimum(): void
    {
        $this->h->billing->add(8, '3.00', 'EUR');

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'BTC'])))->view(8, 'BTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 25.00 USD). Please choose another payment method.', $view->message);
        self::assertSame([], $this->h->transport->requests);
    }

    /**
     * FB-V2-01: a EUR invoice showed "Minimum 23.00 EUR" for BTC next to "Minimum 25.00 USD"
     * for USDT on Tron. After one coded refusal every figure is in the invoice currency.
     */
    public function testAfterOneCodedRefusalEveryMinimumOnTheEuroPickerIsInEuro(): void
    {
        $this->h->billing->add(8, '20.00', 'EUR');
        $this->h->script([
            ScriptedTransport::json(400, ['ok' => false, 'error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for BTC is 23.00 EUR', 'currency' => 'BTC', 'minimumAmount' => 23, 'minimumCurrency' => 'EUR', 'minimumUsd' => 25]]),
        ]);
        $gateway = $this->h->gateway(['LTC', 'BTC', 'USDT_TRC20', 'ETH']);

        $view = (new CheckoutFlow($gateway))->view(8, 'BTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 23.00 EUR). Please choose another payment method.', $view->message);
        self::assertSame(['BTC', 'USDT_TRC20'], $view->blocked, 'USDT on Tron is disabled too, from the learned rate');
        self::assertSame('23.00', $view->minimums['BTC']->amount);
        self::assertSame('23.00', $view->minimums['USDT_TRC20']->amount, '25 USD at the rate Liddie stated (0.92)');
        self::assertSame('9.20', $view->minimums['ETH']->amount);
        $html = (new \LiddieFOSSBilling\Checkout\CheckoutRenderer('https://b.example/', 'https://b.example/p', '20.00', 'EUR', false))->render($view);
        self::assertStringContainsString('>Minimum 23.00 EUR<', $html);
        self::assertDoesNotMatchRegularExpression('/\d USD/', $html, 'No USD figure anywhere on a EUR invoice');

        // The next payer of a small EUR invoice sees the EUR figures before any click.
        $this->h->billing->add(9, '8.00', 'EUR');
        $before = \count($this->h->transport->requests);
        $next = (new CheckoutFlow($this->h->gateway(['LTC', 'BTC', 'USDT_TRC20', 'ETH'])))->view(9, null, $this->urls);
        self::assertSame(['BTC', 'USDT_TRC20', 'ETH'], $next->blocked);
        self::assertSame('9.20', $next->minimums['ETH']->amount);
        self::assertSame($before, \count($this->h->transport->requests), 'No request: the list and the rate are cached');
    }

    public function testWhenEveryCoinIsBelowItsMinimumThePayerIsToldWithoutAPicker(): void
    {
        $this->h->billing->add(8, '3.00', 'EUR');

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'USDT_POLYGON', 'BTC'])))->view(8, null, $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame([], $view->coins, 'No coin on this page can be paid');
        self::assertSame('This amount is below the minimum to pay with crypto (minimum 5.00 USD). Please choose another payment method.', $view->message, 'No coin is chosen and no EUR figure is known yet: the lowest USD minimum Liddie published, never a converted one');
        self::assertSame([], $this->h->transport->requests);
    }

    public function testACodedRefusalQuotesTheExactEuroMinimumAndDisablesTheCoinFromThenOn(): void
    {
        $this->h->billing->add(8, '4.00', 'EUR');
        $this->h->forgetMinimums();
        $this->h->script([
            new TransportException('the minimums list is unreachable'),
            // The exact sandbox answer for a EUR account (captured 2026-12-17).
            ScriptedTransport::json(400, ['ok' => false, 'error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for LTC is 4.60 EUR', 'currency' => 'LTC', 'minimumAmount' => 4.6, 'minimumCurrency' => 'EUR', 'minimumUsd' => 5]]),
        ]);
        $gateway = $this->h->gateway(['LTC', 'DOGE']);

        $view = (new CheckoutFlow($gateway))->view(8, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::BELOW_MINIMUM, $view->reason);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 4.60 EUR). Please choose another payment method.', $view->message);
        self::assertSame(['LTC', 'DOGE'], $view->coins);
        self::assertSame(['LTC'], $view->blocked, 'An unreachable list never disables a coin on its own');
        self::assertSame('4.60', $view->minimums['LTC']->amount);
        self::assertSame([], $this->h->billing->applied);

        // The payer comes back: LTC is refused locally now, without another request.
        $before = \count($this->h->transport->requests);
        $again = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(8, 'LTC', $this->urls);
        self::assertSame(CheckoutView::REFUSED, $again->kind);
        self::assertSame($before, \count($this->h->transport->requests));
    }

    public function testATotalOfExactlyTheLearnedMinimumIsAccepted(): void
    {
        $this->h->billing->add(8, '4.60', 'EUR');
        $this->h->gateway()->minimums()->learn(new PaymentCreationFailed(PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR'), 'LTC');
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['paymentId' => Fixtures::PAYMENT, 'amountPaid' => 0, 'amountPaidExact' => '0']), 201)]);

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(8, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertSame('POST', $this->h->transport->requests[0]['method']);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function lyingMinimumRefusals(): iterable
    {
        $base = ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for LTC is 4.60 EUR', 'currency' => 'LTC', 'minimumAmount' => 4.6, 'minimumCurrency' => 'EUR', 'minimumUsd' => 5];
        yield 'inflated' => [array_merge($base, ['minimumAmount' => 999999])];
        yield 'negative' => [array_merge($base, ['minimumAmount' => -4.6])];
        yield 'string' => [array_merge($base, ['minimumAmount' => 'four'])];
        yield 'missing currency' => [array_diff_key($base, ['minimumCurrency' => true])];
        yield 'other currency' => [array_merge($base, ['minimumCurrency' => 'GBP'])];
        yield 'usd on a eur invoice' => [array_merge($base, ['minimumCurrency' => 'USD', 'minimumAmount' => 5])];
        yield 'absurd rate' => [array_merge($base, ['minimumUsd' => 0.01])];
    }

    /** @param array<string, mixed> $error */
    #[DataProvider('lyingMinimumRefusals')]
    public function testALyingCodedMinimumIsNeverQuotedOrLearned(array $error): void
    {
        $this->h->billing->add(8, '30.00', 'EUR');
        $this->h->script([ScriptedTransport::json(400, ['ok' => false, 'error' => $error]), Fixtures::minimum('LTC', 5)]);

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(8, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertStringNotContainsString('999', (string) $view->message);
        self::assertStringNotContainsString('GBP', (string) $view->message);
        self::assertStringNotContainsString('four', (string) $view->message);
        self::assertDoesNotMatchRegularExpression('/\\d EUR/', (string) $view->message, 'No EUR figure from the lie');
        // A USD figure is only ever Liddie's own minimumUsd of that refusal (MinimumHint::quote()),
        // never converted, and never one the refused total contradicts (core
        // PaymentCreationFailed::consistentWith(): 30.00 EUR is worth at least 24 USD at the
        // worst rate of the band, so "minimum 0.01 USD" is dropped, not quoted).
        $usd = \is_numeric($error['minimumUsd'] ?? null) ? number_format((float) $error['minimumUsd'], 2, '.', '') : null;
        if (str_contains((string) $view->message, 'USD')) {
            self::assertNotNull($usd);
            self::assertStringContainsString('(minimum ' . $usd . ' USD)', (string) $view->message);
            self::assertGreaterThan(24.0, (float) $usd, 'A quoted USD minimum is never one the refused total meets');
        }
        if (($error['minimumUsd'] ?? null) === 0.01) {
            self::assertStringNotContainsString('0.01', (string) $view->message, 'No contradicting figure for a refused 30.00 EUR');
            self::assertDoesNotMatchRegularExpression('/minimum \\d/', (string) $view->message, 'The contradicted anchor leaves no figure at all');
        }
        self::assertNotContains('DOGE', $view->blocked, 'A lie never disables another coin');
        $this->h->billing->add(9, '30.00', 'EUR');
        $next = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(9, null, $this->urls);
        // The certain refusal itself is the final word for that coin and total (core 5ccd305):
        // LTC stays disabled for 30.00 EUR, but no lying figure is kept, quoted or spread.
        self::assertSame(['LTC'], $next->blocked, 'Only the refused coin is disabled');
        self::assertNull($next->minimums['LTC']->amount, 'No figure was learned from the lie');
        self::assertFalse($next->minimums['DOGE']->isDisabled());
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
        self::assertSame('This amount may be below the minimum for the selected payment method. Please choose another payment method.', $view->message, 'No USD figure on a EUR invoice');
        self::assertStringNotContainsString('Payment creation failed', (string) $view->message);
        self::assertSame([], $this->h->billing->applied);
    }

    /**
     * Core 91672d7 rememberRefusal(): a coded refusal whose figure is unusable (here in another
     * currency) marks the total of that coin as refused, so the next payer is refused locally
     * without a request. With learn() alone nothing was kept and every reload asked Liddie again.
     */
    public function testACodedRefusalWithoutAUsableFigureRefusesThatTotalLocallyFromThenOn(): void
    {
        $this->h->billing->add(8, '20.00', 'EUR');
        $this->h->script([
            ScriptedTransport::json(400, ['ok' => false, 'error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for BTC is 21.00 GBP', 'currency' => 'BTC', 'minimumAmount' => 21, 'minimumCurrency' => 'GBP', 'minimumUsd' => 25]]),
        ]);

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, 'BTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 25.00 USD). Please choose another payment method.', $view->message, 'The GBP figure is never quoted: Liddie\'s own USD minimum instead');
        self::assertSame(['BTC'], $view->blocked);

        $before = \count($this->h->transport->requests);
        $again = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, 'BTC', $this->urls);
        self::assertSame(CheckoutView::REFUSED, $again->kind);
        self::assertSame(PaymentCreationFailed::BELOW_MINIMUM, $again->reason);
        self::assertSame($before, \count($this->h->transport->requests), 'Refused locally: no second payment request');
        $picker = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, null, $this->urls);
        self::assertSame(['BTC'], $picker->blocked, 'The picker disables the refused coin before the click');
        self::assertFalse($picker->minimums['LTC']->isDisabled(), 'The marker covers only the refused coin');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function refusalsALowerListOverrides(): iterable
    {
        yield 'stated figure (23.00 EUR at 25 USD)' => [['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for BTC is 23.00 EUR', 'currency' => 'BTC', 'minimumAmount' => 23, 'minimumCurrency' => 'EUR', 'minimumUsd' => 25]];
        yield 'refusal marker (figure in another currency)' => [['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for BTC is 21.00 GBP', 'currency' => 'BTC', 'minimumAmount' => 21, 'minimumCurrency' => 'GBP', 'minimumUsd' => 25]];
    }

    /**
     * The payment page refuses locally (isDisabled()) only while no payment is attached. Once
     * Liddie lowers the minimum, the fresh list must win at once over what the refusal taught:
     * the payable invoice is offered again and its payment is requested.
     *
     * @param array<string, mixed> $error
     */
    #[DataProvider('refusalsALowerListOverrides')]
    public function testAFreshLowerListNoLongerRefusesAPayableInvoice(array $error): void
    {
        $this->h->billing->add(8, '20.00', 'EUR');
        $this->h->script([ScriptedTransport::json(400, ['ok' => false, 'error' => $error])]);
        $first = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, 'BTC', $this->urls);
        self::assertSame(CheckoutView::REFUSED, $first->kind);
        $stillRefused = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, 'BTC', $this->urls);
        self::assertSame(CheckoutView::REFUSED, $stillRefused->kind, 'Refused locally while the list still says 25 USD');

        // Later, Liddie lowers the BTC minimum to 10 USD: 20.00 EUR meets it at any rate in the
        // band. Only a list fetched after the refusal can override it (core 5ccd305).
        $this->h->clock->advance(60);
        $this->h->seedMinimums(['BTC' => '10', 'LTC' => '5']);
        $this->h->script([Fixtures::ok(Fixtures::payment('WAITING', ['paymentId' => Fixtures::PAYMENT, 'currency' => 'BTC', 'amountPaid' => 0, 'amountPaidExact' => '0']), 201)]);

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, 'BTC', $this->urls);

        self::assertSame(CheckoutView::REDIRECT, $view->kind, 'The payable invoice is no longer refused');
        self::assertSame([], $view->blocked);
        self::assertSame('POST', $this->h->transport->requests[0]['method'] ?? null, 'The payment is requested from Liddie');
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

    public function testAnInvoiceCurrencyThatIsNotTheDisplayCurrencyIsExplainedWithoutOfferingOtherCoins(): void
    {
        $this->h->script([ScriptedTransport::json(409, ['ok' => false, 'error' => ['code' => 'DISPLAY_CURRENCY_CHANGED', 'message' => 'Display currency is EUR', 'currency' => 'EUR']])]);

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE', 'USDT_POLYGON'])))->view(Fixtures::INVOICE, 'LTC', $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame(PaymentCreationFailed::UNSUPPORTED_CURRENCY, $view->reason);
        self::assertSame('This payment method is not available for invoices in USD. Please choose another payment method.', $view->message);
        self::assertSame('warning', $view->tone, 'The same warning alert as the below-minimum refusal');
        self::assertSame([], $view->coins, 'Every other coin would be refused the same way: no picker');

        // The next payer is told at once: no request is spent while the refusal is recent.
        $next = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE', 'USDT_POLYGON'])))->view(Fixtures::INVOICE, null, $this->urls);
        self::assertSame(CheckoutView::REFUSED, $next->kind);
        self::assertSame([], $next->coins);
        self::assertCount(1, $this->h->transport->requests);
    }

    public function testAnInvoiceInACurrencyLiddieNeverTakesIsRefusedLocally(): void
    {
        $this->h->billing->add(8, '30.00', 'GBP');

        $view = (new CheckoutFlow($this->h->gateway(['LTC', 'DOGE'])))->view(8, null, $this->urls);

        self::assertSame(CheckoutView::REFUSED, $view->kind);
        self::assertSame('This payment method is not available for invoices in GBP. Please choose another payment method.', $view->message);
        self::assertSame('warning', $view->tone, 'The same warning alert as the below-minimum refusal');
        self::assertSame([], $this->h->transport->requests);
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

        // The merchant fixed the display currency. Once the refusal is older than the local
        // window, the next USD checkout asks Liddie again, and its payment clears the alert.
        $this->h->clock->advance(CheckoutFlow::CURRENCY_REFUSAL_SECONDS + 1);
        $this->h->seedMinimums(Harness::PUBLISHED_MINIMUMS);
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
        self::assertSame('Liddie webhook: payment confirmed by Liddie for invoice #7 (49.90 USD) after reading it back with your API key. The invoice is marked as paid.', $first->note, 'Merchant words with the invoice total and currency, no event name or decision code');
        self::assertCount(1, $this->h->transport->requests, 'The exact replay is answered without a second read-back');
        self::assertStringContainsString('repeats a notification already handled', $second->note);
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
        self::assertStringContainsString('settled in full (0.5 LTC), but it was not credited to the client because the FOSSBilling invoice is canceled', $notes, 'One note, with the amount the core reported');
        self::assertSame(1, \count($this->h->db->fetchAll('SELECT id FROM liddie_note WHERE invoice_id = 7')), 'The core orphan note is merged, not added');
        self::assertStringNotContainsString('ship the order', $notes);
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

    // FB-V3-01: the payer comes back to the payment page, which states the payment

    /** @param array<string, mixed> $payment */
    private function scriptRepeated(array $payment, int $times = 6): void
    {
        $this->h->script(array_fill(0, $times, Fixtures::ok($payment)));
    }

    private function noPaymentWasCreatedOrCancelled(): void
    {
        foreach ($this->h->transport->requests as $request) {
            self::assertSame('GET', $request['method'], 'The return never creates or cancels a payment');
        }
    }

    public function testBackFromAPartialPaymentThePageShowsReceivedRemainingAndContinue(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC', 'BTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertTrue($view->resumed);
        self::assertNotNull($view->checkoutUrl, 'Continue to payment');
        self::assertSame('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.', $view->notice);
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.4 LTC']], $view->figures);
        self::assertSame([Fixtures::PAYMENT], $gateway->orders()->find('7')?->paymentIds);
        $this->noPaymentWasCreatedOrCancelled();
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function closedPayments(): iterable
    {
        yield 'expired' => ['EXPIRED', 'The payment expired before it was completed. You can pay the invoice again.'];
        yield 'cancelled' => ['CANCELLED', 'The payment was cancelled. You can pay the invoice again.'];
    }

    #[DataProvider('closedPayments')]
    public function testBackFromAnExpiredOrCancelledPaymentThePageSaysSoAboveThePickerAndStartsNothing(string $status, string $sentence): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment($status, ['amountPaid' => 0, 'amountPaidExact' => '0']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame($sentence, $view->message);
        self::assertSame('warning', $view->tone);
        self::assertSame(['DOGE', 'LTC'], $view->coins);
        $this->noPaymentWasCreatedOrCancelled();
    }

    #[DataProvider('closedPayments')]
    public function testBackFromAnExpiredOrCancelledPaymentWithOneCoinOffersToPayAgainWithoutStartingIt(string $status, string $sentence): void
    {
        $gateway = $this->h->gateway(['LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment($status, ['amountPaid' => 0, 'amountPaidExact' => '0']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::PAY_AGAIN, $view->kind);
        self::assertSame($sentence, $view->message);
        self::assertSame([Fixtures::PAYMENT], $gateway->orders()->find('7')?->paymentIds, 'No new payment from the return itself');
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testBackWhileThePaymentIsConfirmingThePageSaysSoWithoutAPaymentStep(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('CONFIRMING'));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame('Your payment is being confirmed on the network. This page will update when it is complete.', $view->message);
        self::assertSame([], $view->coins);
    }

    public function testBackFromAFinishedPaymentThePageSaysItIsPaid(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('FINISHED'));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::STATUS, $view->kind);
        self::assertSame('Thank you. Your payment was received and your invoice is paid.', $view->message);
        self::assertSame(1, $this->h->billing->credits(Fixtures::INVOICE));
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function offeredCoins(): iterable
    {
        yield 'several coins' => [['DOGE', 'LTC', 'BTC']];
        yield 'one coin' => [['LTC']];
    }

    /**
     * One return is one Liddie read: the page continues the partial payment from the read the
     * core made, instead of reading it again (openPayment, the payment creator, partialNotice).
     *
     * @param list<string> $coins
     */
    #[DataProvider('offeredCoins')]
    public function testBackFromAPartialPaymentReadsThePaymentOnce(array $coins): void
    {
        $gateway = $this->h->gateway($coins);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertTrue($view->resumed);
        self::assertSame('https://sandbox.liddie.io/invoice/abc123', $view->checkoutUrl);
        self::assertSame('Part of your payment was received, but the invoice total is not covered yet. Send the remaining amount from the Liddie checkout page.', $view->notice);
        self::assertSame([['Received', '0.2 LTC'], ['Remaining', '0.4 LTC']], $view->figures);
        self::assertCount(1, $this->h->transport->requests, 'One return, one Liddie read');
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testBackFromAnExpiredPaymentReadsThePaymentOnce(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertCount(1, $this->h->transport->requests, 'One return, one Liddie read');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function oddPartialReadBacks(): iterable
    {
        yield 'no checkout link' => [['invoiceUrl' => null]];
        yield 'a checkout link on another host' => [['invoiceUrl' => 'https://evil.example/invoice/abc123']];
        yield 'a protocol-relative checkout link' => [['invoiceUrl' => '//evil.example/invoice/abc123']];
        yield 'a checkout link with a backslash host' => [['invoiceUrl' => '/\\evil.example/invoice/abc123']];
        yield 'a lying _id' => [['_id' => Fixtures::PAYMENT_2]];
        yield 'a coin the merchant does not offer' => [['currency' => 'ETH']];
        yield 'bound to another invoice' => [['merchantOrderId' => 'fb-8', 'fiatAmount' => 12.5]];
    }

    /**
     * A read the shortcut cannot trust sends the page down the regular path (the picker, or
     * the payment creator, which reads the payment itself): never a redirect built from it.
     *
     * @param array<string, mixed> $odd
     */
    #[DataProvider('oddPartialReadBacks')]
    public function testBackFromAPartialPaymentWithAnOddReadNeverRedirectsFromIt(array $odd): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->scriptRepeated(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2'] + $odd));

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertNotSame(CheckoutView::REDIRECT, $view->kind, 'No redirect from a read that is not a usable partial payment');
        self::assertNull($view->checkoutUrl);
        $this->noPaymentWasCreatedOrCancelled();
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function fresherReadsTheShortcutMustRecheck(): iterable
    {
        yield 'bound to another store' => [['metadata' => [PaymentBinding::META_STORE => Fixtures::OTHER_STORE, PaymentBinding::META_ORDER => (string) Fixtures::INVOICE, PaymentBinding::META_PLATFORM => 'fossbilling']]];
        yield 'another invoice total' => [['fiatAmount' => 12.5]];
        yield 'a lying _id' => [['_id' => Fixtures::PAYMENT_2]];
        yield 'a repeat deposit' => [['parentPaymentId' => Fixtures::PAYMENT_2]];
        yield 'no longer partially paid (confirming)' => [['status' => 'CONFIRMING']];
        yield 'no longer partially paid (expired)' => [['status' => 'EXPIRED']];
        yield 'no status' => [['status' => null]];
    }

    /**
     * The partial-payment shortcut builds Continue to payment from the read the recorder holds,
     * not from the core's verdict alone: it checks that read again (the binding with the core's
     * PaymentBinding, the PARTIALLY_PAID status, the id). Here a fresher read of the same
     * payment, which the recorder keeps (the latest read wins), arrives right after the core
     * judged the honest one: the page must not redirect from it.
     *
     * @param array<string, mixed> $lie
     */
    #[DataProvider('fresherReadsTheShortcutMustRecheck')]
    public function testBackFromAPartialPaymentTheShortcutRechecksTheReadItUses(array $lie): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']);
        $this->scriptRepeated($partial);
        $this->h->log->onLog = static function (string $level, string $message) use ($gateway, $partial, $lie): void {
            if (str_starts_with($message, 'Return page: the payer came back')) {
                $gateway->readBacks()->observe('GET', 'https://sandbox.liddie.io/api/v1/payments/' . Fixtures::PAYMENT, 200, json_encode(array_merge($partial, $lie), JSON_THROW_ON_ERROR));
            }
        };

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertNotNull($this->h->log->onLog);
        self::assertFalse(
            $view->kind === CheckoutView::REDIRECT && \count($this->h->transport->requests) === 1,
            'Continue to payment is never built from a read that no longer passes the checks',
        );
        $this->noPaymentWasCreatedOrCancelled();
    }

    /** The control case of the test above: an honest fresher read keeps the one-read shortcut. */
    public function testBackFromAPartialPaymentAnHonestFresherReadStillUsesTheShortcut(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $partial = Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']);
        $this->scriptRepeated($partial);
        $this->h->log->onLog = static function (string $level, string $message) use ($gateway, $partial): void {
            if (str_starts_with($message, 'Return page: the payer came back')) {
                $gateway->readBacks()->observe('GET', 'https://sandbox.liddie.io/api/v1/payments/' . Fixtures::PAYMENT, 200, json_encode(['amountPaid' => 0.3, 'amountPaidExact' => '0.3'] + $partial, JSON_THROW_ON_ERROR));
            }
        };

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertSame(CheckoutView::REDIRECT, $view->kind);
        self::assertCount(1, $this->h->transport->requests);
        self::assertSame([['Received', '0.3 LTC'], ['Remaining', '0.3 LTC']], $view->figures, 'The fresher read is the one shown');
    }

    /**
     * FOSSBilling may serve several pages from one process with the same gateway: the second
     * page never reuses a read the first page recorded (the recorder is reset per page).
     */
    public function testASecondPageNeverReusesAReadTheFirstPageRecorded(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('PARTIALLY_PAID', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']))]);
        $first = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
        self::assertSame(CheckoutView::REDIRECT, $first->kind);

        // The payment expired since. The second return falls inside the cooldown (no read-back),
        // so only what this page reads itself may decide.
        $this->scriptRepeated(Fixtures::payment('EXPIRED', ['amount' => 0.6, 'amountExact' => '0.6', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2']));
        $second = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertNotSame(CheckoutView::REDIRECT, $second->kind, 'The first page\'s read is never reused');
        self::assertNull($second->checkoutUrl);
        self::assertNotSame([], $this->h->transport->requests, 'The second page read the payment itself');
    }

    public function testRepeatedReturnsToThePaymentPageReadBackOnceAndStillStateTheRecordedPayment(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);

        (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);
        $again = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls, null, true, true);

        self::assertCount(1, $this->h->transport->requests, 'A reload inside the cooldown spends no API request');
        self::assertSame('The payment expired before it was completed. You can pay the invoice again.', $again->message);
    }

    public function testThePlainLinkAfterAnExpiredPaymentShowsTheSentenceAboveThePicker(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['amountPaid' => 0, 'amountPaidExact' => '0']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertSame('The payment expired before it was completed. You can pay the invoice again.', $view->message);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testThePlainLinkAfterACancelledPaymentWhoseReadBackFailsShowsTheRecordedOutcomeWithoutAPicker(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $gateway->events()->remember('liddie:7:cancelled:' . Fixtures::PAYMENT);
        $this->h->script([ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge(), ScriptedTransport::edgeChallenge()]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::STATUS, $view->kind, 'The pick would be refused: the core reads the latest payment first');
        self::assertSame(Terms::STATUS_CANCELLED, $view->label);
        self::assertSame(CustomerMessages::STATUS_CANCELLED_CHECK_AGAIN, $view->message, 'Never "You can pay the invoice again" without a payment step');
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, $view->note);
        $this->noPaymentWasCreatedOrCancelled();
    }

    public function testAnOpenPaymentReadBackThatLiesAboutItsIdIsNotNamedAsExpired(): void
    {
        $gateway = $this->h->gateway(['DOGE', 'LTC']);
        $gateway->orders()->attachPayment('7', Fixtures::PAYMENT);
        $this->h->script([Fixtures::ok(Fixtures::payment('EXPIRED', ['_id' => Fixtures::PAYMENT_2, 'amountPaid' => 0, 'amountPaidExact' => '0']))]);

        $view = (new CheckoutFlow($gateway))->view(Fixtures::INVOICE, null, $this->urls);

        self::assertSame(CheckoutView::CHOOSE, $view->kind);
        self::assertNull($view->message, 'Another payment\'s state is never shown for this one');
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
