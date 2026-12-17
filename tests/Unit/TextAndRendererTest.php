<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CheckoutRenderer;
use LiddieFOSSBilling\Checkout\CodedMinimum;
use LiddieFOSSBilling\Checkout\MinimumStatus;
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumCheck;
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

    public function testPayerTextsAreInvoiceWordingWithoutOrderOrStoreTerms(): void
    {
        $texts = [];
        foreach (self::REASONS as $reason) {
            $texts[] = Text::forCreationFailure(new PaymentCreationFailed($reason, 'internal detail HTTP 500'), 'EUR');
        }
        foreach (CustomerStatus::cases() as $status) {
            $texts[] = Text::forStatus($status);
        }
        $texts[] = Text::belowMinimum(null);
        $texts[] = Text::belowMinimum(null, 'LTC', true, false);
        $texts[] = Text::allBelowMinimum(null);
        foreach ($texts as $text) {
            self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/D', $text);
            self::assertStringNotContainsString('internal detail', $text);
            self::assertDoesNotMatchRegularExpression('/\border\b|\bstore\b|add items/i', $text, $text);
        }
        self::assertSame('Thank you. Your payment was received and this invoice is paid.', Text::forStatus(CustomerStatus::Paid));
        self::assertSame('This invoice can no longer be paid. Please contact support.', Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_PAYABLE, 'x')));
    }

    public function testBelowMinimumQuotesTheFigureAndTheCoinInTheInvoiceCurrency(): void
    {
        $eur = CodedMinimum::of(4.6, 'EUR');
        self::assertNotNull($eur);

        self::assertSame('The minimum payment for LTC is 4.60 EUR, which is more than this invoice total. Choose another currency.', Text::belowMinimum($eur, 'LTC', true));
        self::assertSame('The minimum payment for USDT on TRON (TRC-20) is 4.60 EUR, which is more than this invoice total. Please choose another payment method.', Text::belowMinimum($eur, 'USDT_TRC20', false));
        self::assertSame('This invoice total is below the minimum payment for this payment method (4.60 EUR). Please choose another payment method.', Text::belowMinimum($eur));
        self::assertSame('This invoice total is below the minimum payment for LTC. Choose another currency.', Text::belowMinimum(null, 'LTC', true));
        self::assertSame('This invoice total may be below the minimum payment for the selected currency (minimum 4.60 EUR). Choose another currency.', Text::belowMinimum($eur, 'LTC', true, false));
        self::assertSame('This invoice total is below the minimum payment of every currency offered (the lowest is 4.60 EUR). Please choose another payment method.', Text::allBelowMinimum($eur));
    }

    public function testUnsupportedCurrencyNamesTheInvoiceCurrencyOnlyWhenItIsAPlainCode(): void
    {
        self::assertSame('Crypto payment is not available for invoices in USD. Please choose another payment method.', Text::unsupportedCurrency('USD'));
        self::assertSame('This payment method does not support the currency of this invoice. Please choose another payment method.', Text::unsupportedCurrency('<b>'));
        self::assertSame('This payment method does not support the currency of this invoice. Please choose another payment method.', Text::unsupportedCurrency(null));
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
        $message = Text::belowMinimum(CodedMinimum::of('25', 'USD'), 'USDT_TRC20', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['USDT_TRC20', 'LTC'], 'USDT_TRC20', $message, 'warning', null, false, PaymentCreationFailed::BELOW_MINIMUM, null, null, [], null, ['USDT_TRC20']));

        self::assertStringContainsString('liddie-message" role="alert">' . htmlspecialchars($message, ENT_QUOTES | ENT_HTML5), $html);
        self::assertMatchesRegularExpression('/value="USDT_TRC20" disabled/', $html);
        self::assertMatchesRegularExpression('/value="LTC" checked/', $html, 'A coin that can be paid is preselected');
        self::assertStringNotContainsString('<script>', $html, 'A refusal never redirects');
    }

    public function testRefusalCarriesItsReasonCodeForTheStoreTooling(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['LTC'], 'LTC', Text::belowMinimum(CodedMinimum::of('25', 'USD')), 'warning', null, false, PaymentCreationFailed::BELOW_MINIMUM));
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
            'BTC' => new MinimumStatus(MinimumCheck::BELOW, CodedMinimum::of('23', 'EUR')),
            'ETH' => new MinimumStatus(MinimumCheck::UNCERTAIN, CodedMinimum::of('10', 'USD')),
            'LTC' => new MinimumStatus(MinimumCheck::MET, CodedMinimum::of('5', 'USD')),
        ];

        $html = $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['BTC', 'ETH', 'LTC'], null, null, null, null, false, null, null, null, $minimums, null, ['BTC']));

        self::assertMatchesRegularExpression('/value="BTC" disabled aria-describedby="liddie-coin-btc-min"/', $html);
        self::assertStringContainsString('>Minimum 23.00 EUR<', $html);
        self::assertStringContainsString('>Minimum 10.00 USD<', $html, 'An uncertain minimum is shown');
        self::assertStringNotContainsString('Minimum 5.00 USD', $html, 'A met minimum is not shown');
        self::assertMatchesRegularExpression('/value="ETH" checked/', $html, 'The first coin that can be paid is preselected');
        self::assertDoesNotMatchRegularExpression('/value="(ETH|LTC)"[^>]*disabled/', $html);
    }

    public function testATileNamesTheNetworkOnlyWhenItAddsInformation(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::CHOOSE, ['LTC', 'USDT_POLYGON']));

        self::assertStringNotContainsString('<span class="liddie-coin-network">Litecoin</span>', $html);
        self::assertStringContainsString('<span class="liddie-coin-network">Polygon</span>', $html);
        self::assertSame('Litecoin (LTC)', CoinCatalogue::description('LTC'));
        self::assertSame('Tether USD (USDT) on TRON (TRC-20)', CoinCatalogue::description('USDT_TRC20'));
        self::assertSame('USDT on Polygon', CoinCatalogue::label('USDT_POLYGON'));
    }

    public function testANoticeIsShownAndStopsTheAutomaticRedirect(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REDIRECT, ['LTC'], 'LTC', null, null, 'https://sandbox.liddie.io/i/abc', false, null, null, null, [], Text::previousPaymentClosed()));

        self::assertStringContainsString('Do not send funds to the address of the previous payment.', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('Litecoin (LTC)', $html);
    }

    public function testAPaidStatusShowsNoPickerAndNoPaymentLink(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '49.90', 'EUR', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus(CustomerStatus::Paid), 'success'));

        self::assertStringContainsString('alert alert-success', $html);
        self::assertStringNotContainsString('name="currency"', $html);
        self::assertStringNotContainsString('liddie-continue', $html);
    }

    public function testCoinCatalogueCoversEveryTickerWithAnIcon(): void
    {
        $assets = \dirname(__DIR__, 2) . '/src/library/Payment/Adapter/Liddie/assets/coins/';
        foreach (CoinCatalogue::COINS as $ticker => $coin) {
            self::assertFileExists($assets . $coin['icon'] . '.svg', $ticker);
            self::assertTrue(CoinCatalogue::isKnown($ticker));
        }
        self::assertFalse(CoinCatalogue::isKnown('ltc'));
        self::assertCount(23, CoinCatalogue::options(), 'Every Liddie ticker can be offered');
    }
}
