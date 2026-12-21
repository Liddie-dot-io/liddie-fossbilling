<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\PayerContext;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use PHPUnit\Framework\TestCase;

/**
 * The adapter shows the method title, the coin names, the minimum line, the status words and
 * the payment-state messages exactly as the core term table defines them (I18n\Terms and the
 * CustomerMessages it points at). The msgids are literals in Text (FOSSBilling's extractor
 * needs them); this test fails the moment one of them drifts from the core.
 */
final class TermsAdoptionTest extends TestCase
{
    private const SOURCE = __DIR__ . '/../../src';
    private const ROOT = __DIR__ . '/../..';

    public function testTheMethodTitleAndCoinSelectorAreTheCoreTerms(): void
    {
        self::assertSame(Terms::PAYMENT_METHOD_TITLE, Text::checkout('title'));
        self::assertSame(Terms::CHOOSE_COIN, Text::checkout('choose'));
        self::assertSame(Terms::COIN_UNAVAILABLE, Text::coinUnavailable());
    }

    public function testTheMinimumLineIsTheCoreLine(): void
    {
        foreach ([['23', 'EUR'], ['4.6', 'EUR'], ['9.2', 'USD'], ['22.991', 'EUR'], ['1500', 'JPY']] as [$amount, $currency]) {
            self::assertSame(Terms::minimumLine($amount, $currency), Text::minimumLine($amount, $currency), $amount . ' ' . $currency);
        }
    }

    public function testCoinNamesAreTheCoreNamesForEveryTicker(): void
    {
        self::assertSame(Terms::tickers(), CoinCatalogue::tickers());
        foreach (Terms::tickers() as $ticker) {
            self::assertSame(Terms::displayName($ticker), CoinCatalogue::label($ticker), $ticker);
            self::assertSame(Terms::displayName($ticker), CoinCatalogue::options()[$ticker], $ticker);
            self::assertSame(Terms::iconFile($ticker), CoinCatalogue::icon($ticker), $ticker);
        }
    }

    public function testStatusWordsAndPaymentStateMessagesAreTheCoreOnes(): void
    {
        foreach (CustomerStatus::cases() as $status) {
            self::assertSame(Terms::statusLabel($status), Text::statusLabel($status), $status->value);
            foreach ([true, false] as $onPaymentPage) {
                self::assertSame(CustomerMessages::forStatus($status, PayerContext::Invoice, $onPaymentPage), Text::forStatus($status, $onPaymentPage), $status->value);
            }
        }
    }

    /** Every payer sentence is the invoice variant: never "order", never "the store" (core 5ccd305). */
    public function testEveryPayerSentenceIsTheInvoiceVariant(): void
    {
        $texts = [];
        foreach (CustomerStatus::cases() as $status) {
            $texts[] = Text::forStatus($status, true);
            $texts[] = Text::forStatus($status, false);
        }
        $reasons = [
            PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::CONFIGURATION, PaymentCreationFailed::ORDER_NOT_FOUND,
            PaymentCreationFailed::ORDER_NOT_PAYABLE, PaymentCreationFailed::UNSUPPORTED_CURRENCY, PaymentCreationFailed::INVALID_AMOUNT,
            PaymentCreationFailed::BELOW_MINIMUM, PaymentCreationFailed::ORDER_CHANGED, PaymentCreationFailed::TEMPORARY,
            PaymentCreationFailed::REJECTED, 'something-new',
        ];
        foreach ($reasons as $reason) {
            foreach ([null, 'LTC'] as $coin) {
                foreach ([true, false] as $certain) {
                    $failure = new PaymentCreationFailed($reason, 'x', null, null, $certain);
                    self::assertSame(CustomerMessages::forRefusal($failure, PayerContext::Invoice, $coin), Text::forCreationFailure($failure, $coin), $reason);
                    $texts[] = Text::forCreationFailure($failure, $coin);
                }
            }
        }
        foreach ($texts as $text) {
            self::assertDoesNotMatchRegularExpression('/\border\b|the store/i', $text);
        }
    }

    /** Every below-minimum variant the core can pick in the invoice context, with and without a figure. */
    public function testBelowMinimumIsTheCoreInvoiceSentenceForEveryVariant(): void
    {
        foreach ([null, 'LTC'] as $coin) {
            foreach ([true, false] as $certain) {
                self::assertSame(CustomerMessages::belowMinimum($coin, $certain, false, PayerContext::Invoice), Text::belowMinimum(null, null, $certain, $coin));
            }
            self::assertSame(sprintf(CustomerMessages::belowMinimum($coin, true, true, PayerContext::Invoice), '23.00', 'EUR'), Text::belowMinimum('23', 'EUR', true, $coin));
            self::assertSame(CustomerMessages::belowMinimum($coin, false, false, PayerContext::Invoice), Text::belowMinimum('23', 'EUR', false, $coin), 'An uncertain refusal never quotes a figure');
        }
        self::assertSame(CustomerMessages::BELOW_MINIMUM_ANY_COIN_INVOICE, Text::belowMinimum(null, null), 'No coin chosen: "to pay with crypto"');
    }

    public function testTheTestModeNoticeIsTheCoreNotice(): void
    {
        self::assertSame(Terms::TEST_MODE_NOTICE, Text::testMode());
        self::assertSame(CustomerMessages::TEST_MODE, Text::testMode());
    }

    /**
     * Text::message() lists every payer sentence as a literal msgid, so FOSSBilling's extractor
     * sees each one. A sentence the core can return but the list misses would still be shown,
     * through a non-literal msgid; this test fails first.
     */
    public function testEveryInvoiceSentenceOfTheCoreIsALiteralMsgid(): void
    {
        $source = (string) file_get_contents(self::SOURCE . '/library/Payment/Adapter/Liddie/lib/src/I18n/Text.php');
        $sentences = [CustomerMessages::TEST_MODE];
        foreach (CustomerStatus::cases() as $status) {
            $sentences[] = CustomerMessages::forStatus($status, PayerContext::Invoice, true);
            $sentences[] = CustomerMessages::forStatus($status, PayerContext::Invoice, false);
        }
        foreach ([null, 'LTC'] as $coin) {
            foreach ([[true, false], [true, true], [false, false]] as [$certain, $figure]) {
                $sentences[] = CustomerMessages::belowMinimum($coin, $certain, $figure, PayerContext::Invoice);
            }
        }
        foreach ([PaymentCreationFailed::NOT_CONFIGURED, PaymentCreationFailed::ORDER_NOT_PAYABLE, PaymentCreationFailed::UNSUPPORTED_CURRENCY, PaymentCreationFailed::INVALID_AMOUNT, PaymentCreationFailed::ORDER_CHANGED, PaymentCreationFailed::TEMPORARY, PaymentCreationFailed::REJECTED] as $reason) {
            $sentences[] = CustomerMessages::forRefusal(new PaymentCreationFailed($reason, 'x'), PayerContext::Invoice, 'LTC');
        }
        foreach (array_unique($sentences) as $sentence) {
            self::assertStringContainsString("self::t('" . $sentence . "')", $source, $sentence);
        }
    }

    /** A payment the adapter cannot find is "Payment not found" (core 91672d7), not the bare "Unknown". */
    public function testAMissingPaymentIsLabelledPaymentNotFound(): void
    {
        self::assertSame(Terms::STATUS_PAYMENT_NOT_FOUND, Text::statusLabel(CustomerStatus::Unknown));
        self::assertSame('Payment not found', Text::statusLabel(CustomerStatus::Unknown));
    }

    public function testShopperMessagesAreTheCoreOnes(): void
    {
        $messages = Terms::shopperMessages();
        self::assertSame($messages['unavailable'], Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::NOT_CONFIGURED, 'x')));
        self::assertSame($messages['temporary'], Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'x')));
        self::assertSame($messages['rejected'], Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::REJECTED, 'x')));
        self::assertSame(CustomerMessages::STATUS_PARTIALLY_PAID_INVOICE_ON_PAYMENT_PAGE, Text::partiallyPaid(), 'Shown above Continue to payment: no "return to the payment page"');
        self::assertSame([[Terms::RECEIVED, '0.3 LTC'], [Terms::REMAINING, '0.3 LTC']], Text::partialFigures('0.3', '0.3', 'LTC'));
        self::assertSame(Terms::RECEIVED, Text::received());
        self::assertSame(Terms::REMAINING, Text::remaining());
        self::assertSame(sprintf(CustomerMessages::unsupportedCurrencyIn(PayerContext::Invoice), 'GBP'), Text::unsupportedCurrency('GBP'));
        self::assertStringContainsString("self::t('" . CustomerMessages::UNSUPPORTED_CURRENCY_NAMED_INVOICE . "')", (string) file_get_contents(self::SOURCE . '/library/Payment/Adapter/Liddie/lib/src/I18n/Text.php'));
    }

    /**
     * The admin page's Environment badge and coin list, and the gateway form's coin field, are
     * the core labels (Terms::ENVIRONMENT_SANDBOX / ENVIRONMENT_PRODUCTION / ACCEPTED_COINS), as
     * literal msgids for the extractors (Twig |trans, __trans()).
     */
    public function testTheAdminEnvironmentAndCoinLabelsAreTheCoreTerms(): void
    {
        $twig = (string) file_get_contents(self::SOURCE . '/modules/Liddie/templates/admin/mod_liddie_index.html.twig');
        self::assertStringContainsString("{{ '" . Terms::ENVIRONMENT . "'|trans }}", $twig);
        self::assertStringContainsString("{{ '" . Terms::ENVIRONMENT_SANDBOX . "'|trans }}", $twig);
        self::assertStringContainsString("{{ '" . Terms::ENVIRONMENT_PRODUCTION . "'|trans }}", $twig);
        self::assertStringContainsString("{{ '" . Terms::ACCEPTED_COINS . "'|trans }}", $twig);
        $adapter = (string) file_get_contents(self::SOURCE . '/library/Payment/Adapter/Liddie/Liddie.php');
        self::assertStringContainsString("'label' => __trans('" . Terms::ACCEPTED_COINS . "')", $adapter);
    }

    /** The review outcome of a webhook names the core review label, and the payer notice is the core one. */
    public function testTheReviewNoteAndTheLastConfirmedNoticeAreTheCoreTerms(): void
    {
        $ipn = (string) file_get_contents(self::SOURCE . '/library/Payment/Adapter/Liddie/lib/src/Ipn/IpnProcessor.php');
        self::assertStringContainsString('Terms::REVIEW_LABEL', $ipn);
        self::assertStringNotContainsString('needs review', $ipn);
        self::assertSame(CustomerMessages::STATUS_LAST_CONFIRMED, Text::lastConfirmed());
        self::assertSame(Terms::shopperMessages()['lastConfirmed'], Text::lastConfirmed());
    }

    /**
     * No local variant of a term-table concept is left anywhere the merchant or the payer reads
     * the adapter: its PHP, its templates (.twig, .tpl), its manifests and XML, the README and the
     * docs. The bundled core (liddie-core/) is the table itself and is not scanned.
     */
    public function testNoOldLocalVariantIsLeftInTheSource(): void
    {
        $old = [
            'Pay with cryptocurrency',
            'Tether USD (USDT)',
            'TRON (TRC-20)',
            'Ethereum (ERC-20)',
            'Avalanche C-Chain',
            'minimum :amount',
            'Minimum :amount :currency',
            'minimum payment of every currency offered',
            'this invoice is paid.',
            'Choose another currency',
            "'On hold'",
            // FB-V3: a second word for the review state next to the core "Under review".
            'Needs review',
            'need review',
            // FB-V3: a second coin name under the tile ("Tether USD", "USD Coin"): the table names a coin "SYMBOL (Network)" only.
            'Tether USD',
            'USD Coin',
            'fullName(',
            'liddie-coin-full',
            // FB-V3: the payment method title is "Pay with crypto", never a bare "Crypto".
            '"Crypto"',
            "'Crypto'",
            'Cryptocurrency (Liddie)',
            // Core 91672d7: the label of a payment that cannot be found is "Payment not found".
            "self::t('Unknown')",
            // Core 5ccd305: the invoice sentences replace the adapter's own refusal wording.
            'can no longer be paid',
            'This invoice cannot be found',
            'Crypto payment is not available for invoices in',
            'your order is confirmed',
            'add items to your order',
            // Core a8d8601: the partial figures are a Received/Remaining list, not inline text.
            'Received: :received',
            'Remaining: :due',
            'Still to pay',
            'Outstanding',
            // Core 0.3.1: the admin environment badge and the coin list use the core labels.
            'Sandbox (test mode)',
            "'Live'|trans",
            'Coins offered',
            // Core 0.3.1: the review state is "Under review" (Terms::REVIEW_LABEL) in the IPN note too.
            's needs review.',
        ];
        $payerOnly = [
            // The order variants of the payer sentences never appear in this adapter's source.
            'You can pay the order again',
            'the order total is not covered',
            'We could not find a payment for this order',
            'being reviewed by the store',
        ];
        $checked = 0;
        foreach ($this->scannedFiles() as $path) {
            $source = (string) file_get_contents($path);
            foreach ([...$old, ...$payerOnly] as $variant) {
                self::assertStringNotContainsString($variant, $source, $path);
            }
            $checked++;
        }
        self::assertGreaterThan(30, $checked);
    }

    /** The scan reaches every kind of file the merchant or the payer reads. */
    public function testTheVariantScanCoversTemplatesManifestsAndDocs(): void
    {
        $kinds = [];
        foreach ($this->scannedFiles() as $path) {
            $kinds[pathinfo($path, PATHINFO_EXTENSION)] = true;
        }
        foreach (['php', 'twig', 'json', 'md'] as $kind) {
            self::assertArrayHasKey($kind, $kinds, $kind);
        }
        self::assertContains(str_replace('\\', '/', realpath(self::ROOT . '/README.md') ?: ''), $this->scannedFiles());
    }

    /** @return list<string> */
    private function scannedFiles(): array
    {
        $paths = [];
        foreach ([self::SOURCE, self::ROOT . '/docs'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getRealPath() ?: $file->getPathname());
                if (str_contains($path, '/liddie-core/') || preg_match('/\.(php|twig|tpl|xml|json|md)$/D', $path) !== 1) {
                    continue;
                }
                $paths[] = $path;
            }
        }
        $paths[] = str_replace('\\', '/', realpath(self::ROOT . '/README.md') ?: self::ROOT . '/README.md');

        return $paths;
    }
}
