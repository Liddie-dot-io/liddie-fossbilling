<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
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
            self::assertSame(CustomerMessages::forStatus($status), Text::forStatus($status), $status->value);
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
        self::assertSame($messages['belowMinimum'], Text::belowMinimum(null, null));
        self::assertSame(sprintf($messages['belowMinimumWithFigure'], '23.00', 'EUR'), Text::belowMinimum('23', 'EUR'));
        self::assertSame($messages['possiblyBelowMinimum'], Text::belowMinimum('23', 'EUR', false));
        self::assertSame($messages['unavailable'], Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::NOT_CONFIGURED, 'x')));
        self::assertSame($messages['temporary'], Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'x')));
        self::assertSame($messages['rejected'], Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::REJECTED, 'x')));
        self::assertSame($messages['partiallyPaid'] . ' Received: 0.3 LTC. Remaining: 0.3 LTC.', Text::partiallyPaid('0.3', '0.3', 'LTC'));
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
        ];
        $checked = 0;
        foreach ($this->scannedFiles() as $path) {
            $source = (string) file_get_contents($path);
            foreach ($old as $variant) {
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
