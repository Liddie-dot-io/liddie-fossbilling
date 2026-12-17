<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CodedMinimum;
use LiddieFOSSBilling\Checkout\Minimums;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\LiddieException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The minimum figures the checkout shows. Every source can lie: the coded refusal, the
 * published list and the cache. A lie may hide a figure, never invent one or disable a coin.
 */
final class MinimumsTest extends TestCase
{
    /** The exact refusal the sandbox gives for 1.00 EUR in LTC (captured 2026-12-17). */
    private const SANDBOX_REFUSAL = ['ok' => false, 'error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'Minimum amount for LTC is 4.60 EUR', 'currency' => 'LTC', 'minimumAmount' => 4.6, 'minimumCurrency' => 'EUR', 'minimumUsd' => 5]];

    public function testTheSandboxRefusalGivesTheExactEuroMinimum(): void
    {
        $minimum = CodedMinimum::fromBody(self::SANDBOX_REFUSAL);

        self::assertNotNull($minimum);
        self::assertSame('4.6', $minimum->amount);
        self::assertSame('EUR', $minimum->currency);
        self::assertSame('4.60', $minimum->display());
    }

    public function testTheCodedMinimumIsFoundAnywhereInTheExceptionChain(): void
    {
        $sdk = new LiddieException('refused', 400, 'AMOUNT_BELOW_MINIMUM', self::SANDBOX_REFUSAL);
        $chain = new \RuntimeException('outer', 0, new \RuntimeException('middle', 0, $sdk));

        self::assertSame('4.6', CodedMinimum::fromFailure($chain)?->amount);
        self::assertNull(CodedMinimum::fromFailure(new LiddieException('refused', 400, 'OTHER_CODE', self::SANDBOX_REFUSAL)));
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function lyingRefusals(): iterable
    {
        $with = static fn (array $error): array => ['ok' => false, 'error' => array_merge(self::SANDBOX_REFUSAL['error'], $error)];
        yield 'negative' => [$with(['minimumAmount' => -4.6])];
        yield 'zero' => [$with(['minimumAmount' => 0])];
        yield 'inflated' => [$with(['minimumAmount' => 1e12])];
        yield 'exponent string' => [$with(['minimumAmount' => '4.6e3'])];
        yield 'markup string' => [$with(['minimumAmount' => '<b>4</b>'])];
        yield 'array' => [$with(['minimumAmount' => [4.6]])];
        yield 'missing currency' => [$with(['minimumCurrency' => null])];
        yield 'coin as currency' => [$with(['minimumCurrency' => 'LTC'])];
        yield 'other fiat' => [$with(['minimumCurrency' => 'GBP'])];
        yield 'other code' => [$with(['code' => 'AMOUNT_BELOW_FEE'])];
        yield 'not an object' => ['Minimum amount for LTC is 4.60 EUR'];
    }

    #[DataProvider('lyingRefusals')]
    public function testALyingRefusalGivesNoFigure(mixed $body): void
    {
        self::assertNull(CodedMinimum::fromBody($body));
    }

    public function testAStringMinimumInPlainDecimalsIsAccepted(): void
    {
        self::assertSame('23', CodedMinimum::fromBody(['error' => ['code' => 'AMOUNT_BELOW_MINIMUM', 'minimumAmount' => '23.00', 'minimumCurrency' => 'eur']])?->amount);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function displays(): iterable
    {
        yield 'integer' => ['23', '23.00'];
        yield 'one decimal' => ['4.6', '4.60'];
        yield 'third decimal rounds up' => ['4.601', '4.61'];
        yield 'carry' => ['9.999', '10.00'];
        yield 'below a cent' => ['0.001', '0.01'];
    }

    #[DataProvider('displays')]
    public function testAMinimumIsDisplayedWithTwoDecimalsNeverRoundedDown(string $amount, string $expected): void
    {
        self::assertSame($expected, CodedMinimum::of($amount, 'EUR')?->display());
    }

    public function testTheBoundaryIsInclusive(): void
    {
        $minimum = CodedMinimum::of('4.6', 'EUR');
        self::assertNotNull($minimum);

        self::assertFalse($minimum->isAbove('4.60', 'EUR'), 'Exactly the minimum is accepted');
        self::assertTrue($minimum->isAbove('4.59', 'EUR'));
        self::assertFalse($minimum->isAbove('4.59', 'USD'), 'Another currency is unknown, not below');
    }

    public function testTheListIsParsedAndEveryOddRowIsDropped(): void
    {
        $raw = json_encode(['ok' => true, 'data' => [
            ['currency' => 'BTC', 'minAmountUsd' => 25],
            ['currency' => 'LTC', 'minAmountUsd' => 5.0],
            ['currency' => 'ETH', 'minAmountUsd' => -10],
            ['currency' => 'DOGE', 'minAmountUsd' => '5'],
            ['currency' => 'SOL', 'minAmountUsd' => 'abc'],
            ['currency' => 'FAKECOIN', 'minAmountUsd' => 1],
            ['currency' => ['x'], 'minAmountUsd' => 1],
            ['currency' => 'XRP', 'minAmountUsd' => 1e9],
            'junk',
        ]], JSON_THROW_ON_ERROR);

        self::assertSame(['BTC' => '25', 'LTC' => '5', 'DOGE' => '5'], Minimums::parse($raw));
        self::assertSame([], Minimums::parse('<html>'));
        self::assertSame([], Minimums::parse('{"ok":true,"data":"x"}'));
    }

    public function testAColdCacheCostsOnePublicRequestWithoutTheKey(): void
    {
        $h = new Harness();
        $h->forgetMinimums();
        $h->script([ScriptedTransport::json(200, ['ok' => true, 'data' => [['currency' => 'LTC', 'minAmountUsd' => 5], ['currency' => 'BTC', 'minAmountUsd' => 25]]])]);
        $minimums = $h->gateway()->minimums();

        self::assertSame(MinimumCheck::BELOW, $minimums->forCoin('LTC', 'USD', '4.99')->status);
        self::assertSame(MinimumCheck::MET, $minimums->forCoin('LTC', 'USD', '5.00')->status);
        self::assertSame(MinimumCheck::BELOW, $minimums->forCoin('BTC', 'EUR', '10.00')->status);
        self::assertSame(MinimumCheck::UNCERTAIN, $minimums->forCoin('BTC', 'EUR', '20.00')->status);

        $request = $h->transport->requests[0];
        self::assertSame('GET', $request['method']);
        self::assertSame('https://sandbox.liddie.io/api/v1/min-orders', $request['url']);
        self::assertArrayNotHasKey('Authorization', $request['headers']);
        self::assertStringNotContainsString('lid_test_', json_encode($request, JSON_THROW_ON_ERROR));

        // The next page view in the TTL reads the cache only.
        $h->gateway()->minimums()->forCoin('LTC', 'USD', '1.00');
        self::assertCount(1, $h->transport->requests);
    }

    public function testAnUnreachableListNeverDisablesACoinAndIsNotAskedAgainForTwoMinutes(): void
    {
        $h = new Harness();
        $h->forgetMinimums();
        $h->script([new TransportException('timeout'), ScriptedTransport::json(200, ['ok' => true, 'data' => [['currency' => 'LTC', 'minAmountUsd' => 5]]])]);

        self::assertSame(MinimumCheck::UNKNOWN, $h->gateway()->minimums()->forCoin('LTC', 'USD', '0.01')->status);
        self::assertSame(MinimumCheck::UNKNOWN, $h->gateway()->minimums()->forCoin('LTC', 'USD', '0.01')->status);
        self::assertCount(1, $h->transport->requests);

        $h->clock->advance(Minimums::UNKNOWN_TTL + 1);
        self::assertSame(MinimumCheck::BELOW, $h->gateway()->minimums()->forCoin('LTC', 'USD', '0.01')->status);
    }

    public function testAPoisonedCacheEntryIsIgnored(): void
    {
        $h = new Harness();
        $h->db->execute('UPDATE liddie_meta SET value = ? WHERE name = ?', ['{"at":"now","ok":true,"usd":{"LTC":"-5"}}', 'minimums:published:sandbox']);
        $h->script([new TransportException('down')]);

        self::assertSame(MinimumCheck::UNKNOWN, $h->gateway()->minimums()->forCoin('LTC', 'USD', '1.00')->status);
    }

    public function testALearnedEuroMinimumIsExactAndExpires(): void
    {
        $h = new Harness();
        $minimums = $h->gateway()->minimums();
        $stated = CodedMinimum::of(4.6, 'EUR');
        self::assertNotNull($stated);

        $minimums->learn('LTC', $stated);

        self::assertSame(MinimumCheck::BELOW, $minimums->forCoin('LTC', 'EUR', '4.59')->status);
        self::assertSame(MinimumCheck::MET, $minimums->forCoin('LTC', 'EUR', '4.60')->status);
        self::assertSame('4.60 EUR', ($minimums->forCoin('LTC', 'EUR', '3.00')->minimum?->display() ?? '') . ' ' . ($minimums->forCoin('LTC', 'EUR', '3.00')->minimum->currency ?? ''));

        $h->clock->advance(Minimums::LEARNED_TTL + 1);
        $h->seedMinimums(Harness::PUBLISHED_MINIMUMS);
        self::assertSame('USD', $h->gateway()->minimums()->forCoin('LTC', 'EUR', '3.00')->minimum?->currency, 'Back to the published figure');
    }

    public function testALearnedMinimumThatDisagreesWithThePublishedOneIsRefused(): void
    {
        $h = new Harness();
        $minimums = $h->gateway()->minimums();
        $inflated = CodedMinimum::of(500, 'EUR');
        self::assertNotNull($inflated);

        $minimums->learn('LTC', $inflated);

        self::assertNull($minimums->learned('LTC', 'EUR'));
        self::assertSame(MinimumCheck::MET, $minimums->forCoin('LTC', 'EUR', '49.90')->status, 'One lying answer cannot disable a coin');
        self::assertStringContainsString('disagrees with the published minimum', $h->log->dump());
    }

    public function testTheLowestMinimumDecidesWhenThePayerChoosesOnTheLiddiePage(): void
    {
        $h = new Harness();

        self::assertSame(MinimumCheck::BELOW, $h->gateway()->minimums()->forAnyCoin('USD', '4.99')->status);
        self::assertSame('5', $h->gateway()->minimums()->forAnyCoin('USD', '4.99')->minimum?->amount);
        self::assertSame(MinimumCheck::MET, $h->gateway()->minimums()->forAnyCoin('USD', '5.00')->status);
    }
}
