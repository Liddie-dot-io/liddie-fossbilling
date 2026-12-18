<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CheckoutRenderer;
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumHint;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use PHPUnit\Framework\TestCase;

final class TextAndRendererTest extends TestCase
{
    private const REASONS = [
        PaymentCreationFailed::NOT_CONFIGURED,
        PaymentCreationFailed::CONFIGURATION,
        PaymentCreationFailed::ORDER_NOT_FOUND,
        PaymentCreationFailed::ORDER_NOT_PAYABLE,
        PaymentCreationFailed::UNSUPPORTED_CURRENCY,
        PaymentCreationFailed::INVALID_AMOUNT,
        PaymentCreationFailed::BELOW_MINIMUM,
        PaymentCreationFailed::ORDER_CHANGED,
        PaymentCreationFailed::TEMPORARY,
        'something-new',
    ];

    public function testPayerTextsArePlainAsciiAndCarryNoInternals(): void
    {
        $texts = [];
        foreach (self::REASONS as $reason) {
            $texts[] = Text::forCreationFailure(new PaymentCreationFailed($reason, 'internal detail HTTP 500'), 'LTC');
            $texts[] = Text::forCreationFailure(new PaymentCreationFailed($reason, 'internal detail HTTP 500'), null);
        }
        foreach (CustomerStatus::cases() as $status) {
            $texts[] = Text::forStatus($status, true);
            $texts[] = Text::forStatus($status, false);
            $texts[] = Text::statusLabel($status);
        }
        $texts[] = Text::belowMinimum(null, null);
        $texts[] = Text::belowMinimum('4.6', 'EUR', false);
        foreach ($texts as $text) {
            self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/D', $text);
            self::assertStringNotContainsString('internal detail', $text);
        }
        self::assertSame('This invoice cannot be paid. Please contact support.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_PAYABLE, 'x')));
    }

    public function testBelowMinimumQuotesTheFigureInTheInvoiceCurrencyOnly(): void
    {
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 4.60 EUR). Please choose another payment method.', Text::belowMinimum('4.6', 'EUR', true, 'LTC'));
        self::assertSame('This amount is below the minimum for the selected payment method (minimum 23.00 EUR). Please choose another payment method.', Text::belowMinimum('22.991', 'EUR', true, 'LTC'), 'A minimum is never shown lower than it is');
        self::assertSame('This amount is below the minimum for the selected payment method. Please choose another payment method.', Text::belowMinimum(null, 'EUR', true, 'LTC'));
        self::assertSame('This amount is below the minimum for the selected payment method. Please choose another payment method.', Text::belowMinimum('-1', 'EUR', true, 'LTC'));
        self::assertSame('This amount is below the minimum for the selected payment method. Please choose another payment method.', Text::belowMinimum('5', '<b>', true, 'LTC'));
        self::assertSame('This amount may be below the minimum for the selected payment method. Please choose another payment method.', Text::belowMinimum('4.6', 'EUR', false, 'LTC'), 'An uncertain refusal never quotes a figure');
        self::assertSame('Minimum 23.00 EUR', Text::minimumLine('23', 'EUR'));
        self::assertNull(Text::minimumLine('0', 'EUR'));
    }

    /** No coin chosen (the payer picks on Liddie, or every offered coin is below): never "the selected payment method". */
    public function testBelowMinimumWithoutACoinSaysToPayWithCrypto(): void
    {
        self::assertSame('This amount is below the minimum to pay with crypto. Please choose another payment method.', Text::belowMinimum(null, null));
        self::assertSame('This amount is below the minimum to pay with crypto (minimum 4.60 EUR). Please choose another payment method.', Text::belowMinimum('4.6', 'EUR'));
        self::assertSame('This amount may be below the minimum to pay with crypto. Please choose another payment method.', Text::belowMinimum('4.6', 'EUR', false));
        self::assertSame('This amount is below the minimum to pay with crypto. Please choose another payment method.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::BELOW_MINIMUM, 'x')));
        self::assertSame('This amount is below the minimum for the selected payment method. Please choose another payment method.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::BELOW_MINIMUM, 'x'), 'LTC'));
    }

    public function testRefusalsUseTheCoreInvoiceSentences(): void
    {
        self::assertSame('This payment method does not support the currency of this invoice. Please choose another payment method.', Text::unsupportedCurrency());
        self::assertSame('This payment method does not support the currency of this invoice. Please choose another payment method.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::UNSUPPORTED_CURRENCY, 'x'), 'LTC'));
        self::assertSame('This invoice cannot be paid. Please contact support.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_FOUND, 'x')));
        self::assertSame('This invoice total cannot be paid with this payment method. Please choose another payment method.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::INVALID_AMOUNT, 'x')));
        self::assertSame('This invoice changed after the payment started. Please contact support.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::ORDER_CHANGED, 'x')));
    }

    /** The unsupported-currency refusal names the invoice currency; an odd stored value is never printed. */
    public function testTheUnsupportedCurrencyRefusalNamesTheInvoiceCurrency(): void
    {
        self::assertSame('This payment method is not available for invoices in GBP. Please choose another payment method.', Text::unsupportedCurrency('GBP'));
        self::assertSame('This payment method is not available for invoices in GBP. Please choose another payment method.', Text::unsupportedCurrency(' gbp '));
        foreach (['', 'GBPX', 'G1P', '<b>', 'EU', 'G P', "GB\0"] as $odd) {
            self::assertSame('This payment method does not support the currency of this invoice. Please choose another payment method.', Text::unsupportedCurrency($odd), 'Attacker-shaped code: ' . json_encode($odd));
        }
    }

    public function testThePartialFiguresAreALabelValueListUnderTheNotice(): void
    {
        self::assertSame([['Received', '0.3 LTC'], ['Remaining', '0.25 LTC']], Text::partialFigures('0.3', '0.25', 'LTC'));
        self::assertSame([['Received', '0.3 USDT']], Text::partialFigures('0.3', null, 'USDT_TRC20'), 'No Remaining row when the due amount is unknown');
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'EUR', true);
        $html = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/i/abc', true, null, null, null, [], Text::partiallyPaid(), [], [['Received', '0.3 LTC'], ['Remaining', '<b>1</b> LTC']]));
        self::assertStringContainsString('Send the remaining amount from the Liddie checkout page.<dl class="liddie-figures"><div><dt>Received</dt><dd>0.3 LTC</dd></div><div><dt>Remaining</dt><dd>&lt;b&gt;1&lt;/b&gt; LTC</dd></div></dl></div>', $html);
        self::assertStringNotContainsString('Received:', $html, 'The figures are no longer inline in the sentence');
        $plain = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/i/abc', false, null, null, null, [], Text::previousPaymentClosed()));
        self::assertStringNotContainsString('liddie-figures">', $plain, 'No empty list on a notice without figures');
    }

    public function testTheSandboxShowsTheCoreTestModeNoticeOnEveryView(): void
    {
        $sandbox = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', false, true);
        $live = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', false, false);
        $views = [
            new CheckoutView(CheckoutView::CHOOSE, ['LTC', 'DOGE']),
            new CheckoutView(CheckoutView::REFUSED, ['LTC'], 'LTC', Text::belowMinimum('25', 'USD', true, 'LTC'), 'warning', null, false, PaymentCreationFailed::BELOW_MINIMUM),
            new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus(CustomerStatus::Paid, false), 'success'),
            new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/invoice/abc'),
        ];
        foreach ($views as $view) {
            self::assertStringContainsString('<p class="liddie-test-mode" role="note">Test mode: no real money is moved.</p>', $sandbox->render($view), $view->kind);
            self::assertStringNotContainsString('Test mode', $live->render($view), $view->kind);
        }
    }

    /**
     * FOSSBilling's payment page heads every gateway with "Processing Payment..." / "Thank you
     * for your patience." The Liddie box hides that header on its own card only, so its own
     * title ("Pay with crypto") heads the page.
     */
    public function testTheBoxHidesFossbillingsGenericHeaderOnItsOwnCardOnly(): void
    {
        $html = (new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', false))->render(new CheckoutView(CheckoutView::CHOOSE, ['LTC']));

        self::assertStringContainsString('.card:has(>.card-body>.liddie-checkout)>.card-header{display:none}', $html);
        self::assertStringNotContainsString('Processing Payment', $html);
        self::assertStringContainsString('<h2 class="liddie-head-title">Pay with crypto</h2>', $html);
    }

    public function testEveryCheckoutTextExistsAndIsPlainAscii(): void
    {
        foreach (['title', 'intro', 'intro_hosted', 'choose', 'continue', 'redirecting', 'resume', 'network_fee', 'other_currency', 'secured', 'invoice_total'] as $key) {
            self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/D', Text::checkout($key), $key);
        }
        $this->expectException(\InvalidArgumentException::class);
        Text::checkout('nope');
    }

    public function testPickerListsTheOfferedCoinsAndEscapesEverything(): void
    {
        $renderer = new CheckoutRenderer('https://billing.example/assets/"x/', 'https://billing.example/invoice/banklink/h"><script>/3', '49.90', 'USD<i>', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['LTC', 'USDT_TRC20']));

        self::assertStringContainsString('data-liddie-status="choose"', $html);
        self::assertStringContainsString('value="LTC"', $html);
        self::assertStringContainsString('value="USDT_TRC20"', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringContainsString('method="get"', $html);
        self::assertMatchesRegularExpression('/^[\x09\x0A\x0D\x20-\x7E]+$/D', $html, 'No glyphs or emojis in the checkout');
    }

    public function testRefusalShowsTheMessageAndDisablesTheRefusedCoin(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', true);
        $message = Text::belowMinimum('25', 'USD', true, 'USDT_TRC20');

        $html = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['USDT_TRC20', 'LTC'], 'USDT_TRC20', $message, 'warning', null, false, PaymentCreationFailed::BELOW_MINIMUM, null, null, [], null, ['USDT_TRC20']));

        self::assertStringContainsString('liddie-message" role="alert">' . htmlspecialchars($message, ENT_QUOTES | ENT_HTML5), $html);
        self::assertMatchesRegularExpression('/value="USDT_TRC20" disabled/', $html);
        self::assertMatchesRegularExpression('/value="LTC" checked/', $html, 'A coin that can be paid is preselected');
        self::assertStringNotContainsString('<script>', $html, 'A refusal never redirects');
    }

    public function testRefusalCarriesItsReasonCodeForTheStoreTooling(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['LTC'], 'LTC', Text::belowMinimum('25', 'USD'), 'warning', null, false, PaymentCreationFailed::BELOW_MINIMUM));
        $odd = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['LTC'], 'LTC', 'x', 'warning', null, false, '"><script>'));

        self::assertStringContainsString('data-liddie-status="refused" data-liddie-reason="below_minimum"', $html);
        self::assertStringNotContainsString('data-liddie-reason', $odd);
    }

    public function testConfirmSwitchOffersToKeepTheOpenPaymentOrCancelItWithTheToken(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/invoice/banklink/abc/3', '35.00', 'EUR', true);
        $token = str_repeat('ab', 16);

        $html = $renderer->render(new CheckoutView(CheckoutView::CONFIRM_SWITCH, ['LTC', 'DOGE'], 'DOGE', Text::switchWarning('LTC'), 'warning', null, false, null, 'LTC', $token));

        self::assertStringContainsString('data-liddie-status="confirm_switch"', $html);
        self::assertStringContainsString('href="https://b.example/invoice/banklink/abc/3?currency=LTC"', $html);
        self::assertStringContainsString('href="https://b.example/invoice/banklink/abc/3?currency=DOGE&amp;confirm_switch=' . $token . '"', $html);
        self::assertStringContainsString('Continue the payment in LTC', $html);
        self::assertStringContainsString('Cancel it and pay in DOGE', $html);
        self::assertStringNotContainsString('<script>', $html, 'Nothing happens without a click');
        self::assertMatchesRegularExpression('/^[\x09\x0A\x0D\x20-\x7E]+$/D', $html);
    }

    public function testRedirectRendersTheLinkAndASafeAutoRedirect(): void
    {
        $url = "https://sandbox.liddie.io/i/abc?x=1&y=');alert(1);//";
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'USD', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/i/abc', false));
        self::assertStringContainsString('href="https://sandbox.liddie.io/i/abc"', $html);
        self::assertStringContainsString('window.location.assign("https://sandbox.liddie.io/i/abc")', $html);

        $hostile = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, $url, false));
        self::assertStringContainsString('href="https://sandbox.liddie.io/i/abc?x=1&amp;y=&apos;);alert(1);//"', $hostile);
        self::assertStringContainsString('assign("https://sandbox.liddie.io/i/abc?x=1\\u0026y=\\u0027);alert(1);//")', $hostile);
        self::assertSame(1, substr_count($hostile, '<script>'));
    }

    public function testAResumedPaymentIsNotAutoRedirectedAndANonHttpsLinkIsNeverRendered(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'USD', true);

        $resumed = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/i/abc', true));
        self::assertStringNotContainsString('<script>', $resumed);

        foreach (['javascript:alert(1)', 'http://sandbox.liddie.io/i/abc', '//evil.example/x', ''] as $bad) {
            $html = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, $bad, false));
            self::assertStringNotContainsString('href="' . $bad, $html, $bad);
            self::assertStringNotContainsString('<script>', $html, $bad);
        }
    }

    public function testPickerShowsTheMinimumOnEachTileAndDisablesOnlyTheBlockedCoins(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '10.00', 'EUR', true);
        $minimums = [
            'BTC' => new MinimumHint('BTC', MinimumCheck::BELOW, '23.00', 'EUR', 'Minimum 23.00 EUR'),
            'ETH' => new MinimumHint('ETH', MinimumCheck::UNCERTAIN, '9.20', 'EUR', 'Minimum 9.20 EUR'),
            'LTC' => new MinimumHint('LTC', MinimumCheck::MET, '4.60', 'EUR', 'Minimum 4.60 EUR'),
            'USDT_TRC20' => new MinimumHint('USDT_TRC20', MinimumCheck::BELOW, null, 'EUR', null),
        ];

        $html = $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['BTC', 'ETH', 'LTC', 'USDT_TRC20'], null, null, null, null, false, null, null, null, $minimums, null, ['BTC', 'USDT_TRC20']));

        self::assertMatchesRegularExpression('/value="BTC" disabled aria-describedby="liddie-coin-btc-min"/', $html);
        self::assertStringContainsString('>Minimum 23.00 EUR<', $html);
        self::assertStringContainsString('>Minimum 9.20 EUR<', $html, 'A minimum close to the total is shown');
        self::assertStringNotContainsString('Minimum 4.60 EUR', $html, 'A met minimum is not shown');
        self::assertMatchesRegularExpression('/id="liddie-coin-usdt_trc20-min">Unavailable</', $html, 'A disabled coin without a figure says why it cannot be picked');
        self::assertMatchesRegularExpression('/value="ETH" checked/', $html, 'The first coin that can be paid is preselected');
        self::assertDoesNotMatchRegularExpression('/value="(ETH|LTC)"[^>]*disabled/', $html);
    }

    public function testTilesUseTheCoreCoinNamesAndIcons(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/lib/Liddie/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['LTC', 'USDT_TRC20', 'ETH_BASE', 'USDC_SOL']));

        self::assertStringContainsString('<span class="liddie-coin-name">LTC (Litecoin)</span></span>', $html);
        self::assertStringContainsString('<span class="liddie-coin-name">USDT (Tron)</span></span>', $html);
        self::assertStringContainsString('<span class="liddie-coin-name">ETH (Base)</span></span>', $html);
        self::assertStringContainsString('<span class="liddie-coin-name">USDC (Solana)</span></span>', $html);
        // FB-V3: the tile is named by the one core format "SYMBOL (Network)" only, with no
        // second name line ("Tether USD", "USD Coin") that the term table does not show.
        self::assertStringNotContainsString('Tether USD', $html);
        self::assertStringNotContainsString('USD Coin', $html);
        self::assertStringNotContainsString('liddie-coin-full', $html);
        self::assertStringContainsString('src="https://b.example/lib/Liddie/liddie-core/assets/coins/ltc.svg"', $html);
        self::assertStringContainsString('src="https://b.example/lib/Liddie/liddie-core/assets/coins/base.svg"', $html);
        self::assertStringContainsString('src="https://b.example/lib/Liddie/assets/liddie.svg"', $html);
        self::assertSame('USDT (Polygon)', CoinCatalogue::label('USDT_POLYGON'));
    }

    public function testPayAgainStatesThePaymentAndLinksToThePaymentPageWithoutRedirecting(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/lib/Liddie/', 'https://b.example/invoice/banklink/h/3', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::PAY_AGAIN, [], null, 'The payment expired before it was completed. You can pay the invoice again.', 'warning'));

        self::assertStringContainsString('data-liddie-status="pay_again"', $html);
        self::assertStringContainsString('>The payment expired before it was completed. You can pay the invoice again.<', $html);
        self::assertStringContainsString('<a class="btn btn-primary liddie-continue" href="https://b.example/invoice/banklink/h/3">Continue to payment</a>', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('liddie_return', $html, 'Paying again leaves the return page');
    }

    public function testAPickerShowsTheStateOfTheClosedPaymentAboveTheCoins(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/lib/Liddie/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['LTC', 'DOGE'], null, 'The payment was cancelled. You can pay the invoice again.', 'warning'));

        self::assertMatchesRegularExpression('/class="alert alert-warning liddie-message" role="status">The payment was cancelled\. You can pay the invoice again\.<\/div>.*<form method="get"/s', $html);
    }

    /**
     * At 390px the client theme's fixed "Top" link covered the coin list and the network-fee
     * sentence before the payer scrolled. Every view of the card hides it below 992px, by the
     * theme's own markup (a.position-fixed.btn[href="#top"]); wider screens keep it.
     */
    public function testEveryViewOfTheCardHidesTheThemesTopLinkOnNarrowScreens(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', false);
        $rule = "@media (max-width:991.98px){a.position-fixed.btn[href='#top']{display:none!important}}";
        foreach ([
            new CheckoutView(CheckoutView::CHOOSE, ['LTC']),
            new CheckoutView(CheckoutView::CHOOSE, ['LTC'], null, 'The payment expired. You can pay the invoice again.', 'warning'),
        ] as $view) {
            $html = $renderer->render($view);
            self::assertStringContainsString($rule, $html);
            self::assertStringNotContainsString('href="#top"', $html, 'the card adds no such link of its own');
        }
        self::assertStringNotContainsString('padding-bottom:4.5rem', $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['LTC'])), 'no empty band under the card any more');
    }

    /** FB-V3: at 390px the header buttons of the admin page overflowed (flex-nowrap) and the page scrolled sideways. */
    public function testTheAdminHeaderButtonsWrapOnNarrowScreens(): void
    {
        $twig = (string) file_get_contents(__DIR__ . '/../../src/modules/Liddie/templates/admin/mod_liddie_index.html.twig');

        self::assertStringContainsString('<div class="card-actions btn-list liddie-actions">', $twig);
        self::assertStringNotContainsString('flex-nowrap', $twig);
        self::assertStringContainsString('.liddie-actions { flex-wrap: wrap;', $twig);
    }

    public function testANoticeIsShownAndStopsTheAutomaticRedirect(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/i/abc', false, null, null, null, [], Text::previousPaymentClosed()));

        self::assertStringContainsString('Do not send funds to the address of the previous payment.', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('LTC (Litecoin)', $html);
    }

    public function testAPaidStatusShowsNoPickerAndNoPaymentLink(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus(CustomerStatus::Paid, false), 'success'));

        self::assertStringContainsString('alert alert-success', $html);
        self::assertStringNotContainsString('name="currency"', $html);
        self::assertStringNotContainsString('liddie-continue', $html);
    }

    public function testEveryTickerHasACoreNameAndAnIconInTheBundledCoreIconSet(): void
    {
        $icons = \dirname(__DIR__, 2) . '/src/library/Payment/Adapter/Liddie/liddie-core/assets/coins/';
        foreach (CoinCatalogue::tickers() as $ticker) {
            $icon = CoinCatalogue::icon($ticker);
            self::assertNotNull($icon, $ticker);
            self::assertFileExists($icons . $icon, $ticker);
            self::assertTrue(CoinCatalogue::isKnown($ticker));
        }
        self::assertFalse(CoinCatalogue::isKnown('ltc'));
        self::assertCount(23, CoinCatalogue::options(), 'Every Liddie ticker can be offered');
        self::assertDirectoryDoesNotExist(\dirname(__DIR__, 2) . '/src/library/Payment/Adapter/Liddie/assets/coins', 'No local copy of the coin icons');
    }

    public function testTheLitecoinIconIsTheOfficialBlueNotTheOldGrey(): void
    {
        $svg = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/library/Payment/Adapter/Liddie/liddie-core/assets/coins/ltc.svg');

        self::assertStringContainsStringIgnoringCase('#345D9D', $svg);
        self::assertStringNotContainsStringIgnoringCase('#BFBBBB', $svg);
    }
}
