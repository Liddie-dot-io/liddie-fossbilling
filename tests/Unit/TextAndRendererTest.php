<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CheckoutRenderer;
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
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

    public function testPayerTextsAreTheCanonicalCoreStrings(): void
    {
        foreach (self::REASONS as $reason) {
            $failure = new PaymentCreationFailed($reason, 'internal detail HTTP 500');
            self::assertSame(CustomerMessages::forCreationFailure($failure), Text::forCreationFailure($failure), $reason);
        }
        foreach (CustomerStatus::cases() as $status) {
            self::assertSame(CustomerMessages::forStatus($status), Text::forStatus($status), $status->name);
        }
        self::assertSame(sprintf(CustomerMessages::BELOW_MINIMUM_WITH_AMOUNT, '25.00'), Text::belowMinimum('25'));
        $uncertain = new PaymentCreationFailed(PaymentCreationFailed::BELOW_MINIMUM, 'internal', null, null, false);
        self::assertSame(CustomerMessages::forCreationFailure($uncertain), Text::forCreationFailure($uncertain));
        self::assertSame(CustomerMessages::POSSIBLY_BELOW_MINIMUM, Text::belowMinimum(null, false));
        self::assertSame(sprintf(CustomerMessages::POSSIBLY_BELOW_MINIMUM_WITH_AMOUNT, '25.00'), Text::belowMinimum('25', false));
    }

    /** @return iterable<string, array{0: ?string, 1: ?string}> */
    public static function amounts(): iterable
    {
        yield 'integer' => ['25', '25.00'];
        yield 'one decimal' => ['2.5', '2.50'];
        yield 'long decimals' => ['1.23450000', '1.2345'];
        yield 'leading zeros' => ['0005.1', '5.10'];
        yield 'zero' => ['0', '0.00'];
        yield 'negative' => ['-5', null];
        yield 'exponent' => ['1e3', null];
        yield 'markup' => ['<b>5</b>', null];
        yield 'null' => [null, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('amounts')]
    public function testMinimumIsFormattedOrLeftOut(?string $input, ?string $expected): void
    {
        self::assertSame($expected, Text::formatUsd($input));
    }

    public function testBelowMinimumWithoutAReadableMinimumStillSaysBelowMinimum(): void
    {
        self::assertSame(CustomerMessages::BELOW_MINIMUM, Text::belowMinimum('abc'));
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
        $message = Text::belowMinimum('25');

        $html = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['USDT_TRC20', 'LTC'], 'USDT_TRC20', $message, 'warning'));

        self::assertStringContainsString('liddie-message" role="alert">' . htmlspecialchars($message, ENT_QUOTES | ENT_HTML5), $html);
        self::assertMatchesRegularExpression('/value="USDT_TRC20" disabled/', $html);
        self::assertStringNotContainsString('<script>', $html, 'A refusal never redirects');
    }

    public function testRefusalCarriesItsReasonCodeForTheStoreTooling(): void
    {
        $renderer = new CheckoutRenderer('https://b.example/a/', 'https://b.example/p', '3.00', 'USD', true);

        $html = $renderer->render(new CheckoutView(CheckoutView::REFUSED, ['LTC'], 'LTC', Text::belowMinimum('25'), 'warning', null, false, PaymentCreationFailed::BELOW_MINIMUM));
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
        self::assertStringContainsString('Continue the payment in LTC (Litecoin)', $html);
        self::assertStringContainsString('Cancel it and pay in DOGE (Dogecoin)', $html);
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
