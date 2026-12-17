<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testAValidSandboxConfigHasNoProblems(): void
    {
        self::assertSame([], GatewayConfig::problems(Fixtures::config()));
        $config = GatewayConfig::fromArray(Fixtures::config());
        self::assertSame(Environment::Sandbox, $config->environment);
        self::assertTrue($config->isComplete());
        self::assertSame(Fixtures::GATEWAY, $config->gatewayId);
    }

    public function testTestModeSelectsTheKeysOfThatMode(): void
    {
        $live = GatewayConfig::fromArray(Fixtures::config(['LTC'], ['test_mode' => '0', 'api_key' => Fixtures::LIVE_KEY, 'webhook_secret' => Fixtures::SECRET]));

        self::assertSame(Environment::Production, $live->environment);
        self::assertSame(Fixtures::LIVE_KEY, $live->apiKey());
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function badConfigs(): iterable
    {
        yield 'missing sandbox key' => [['test_api_key' => ''], 'sandbox API key'];
        yield 'live key in test mode' => [['test_api_key' => Fixtures::LIVE_KEY], 'lid_test_'];
        yield 'missing secret' => [['test_webhook_secret' => ''], 'webhook signing secret'];
        yield 'short secret' => [['test_webhook_secret' => 'abc'], '64-character'];
        yield 'missing live key' => [['test_mode' => false], 'live API key'];
        yield 'lifetime above 2880 minutes' => [['expires_in_minutes' => '2881'], 'between 1 and 2880 minutes'];
        yield 'lifetime of zero minutes' => [['expires_in_minutes' => '0'], 'between 1 and 2880 minutes'];
        yield 'lifetime with a fraction' => [['expires_in_minutes' => '1.5'], 'between 1 and 2880 minutes'];
        yield 'lifetime with an exponent' => [['expires_in_minutes' => '1e3'], 'between 1 and 2880 minutes'];
        yield 'negative lifetime' => [['expires_in_minutes' => '-5'], 'between 1 and 2880 minutes'];
        yield 'lifetime as an array' => [['expires_in_minutes' => ['60']], 'between 1 and 2880 minutes'];
    }

    /** @param array<string, mixed> $override */
    #[\PHPUnit\Framework\Attributes\DataProvider('badConfigs')]
    public function testProblemsAreExplainedWithoutEchoingTheValues(array $override, string $expected): void
    {
        $problems = GatewayConfig::problems(Fixtures::config(['LTC'], $override));

        self::assertNotSame([], $problems);
        self::assertStringContainsString($expected, implode(' ', $problems));
        foreach ($problems as $problem) {
            self::assertStringNotContainsString(Fixtures::LIVE_KEY, $problem);
            self::assertStringNotContainsString(Fixtures::API_KEY, $problem);
        }
    }

    public function testOnlyKnownCoinsAreOfferedOnceInTheMerchantOrder(): void
    {
        $config = GatewayConfig::fromArray(Fixtures::config(['usdt_trc20', 'LTC', 'NOPE', 'LTC', '<b>']));
        self::assertSame(['USDT_TRC20', 'LTC'], $config->payCurrencies);

        $csv = GatewayConfig::fromArray(Fixtures::config([], ['pay_currencies' => 'BTC, DOGE']));
        self::assertSame(['BTC', 'DOGE'], $csv->payCurrencies);
    }

    public function testASingleCoinIsSelectedAutomaticallyAndAnUnofferedOneIsRefused(): void
    {
        self::assertSame('LTC', GatewayConfig::fromArray(Fixtures::config(['LTC']))->toSettings(Fixtures::STORE)->payCurrency);
        self::assertNull(GatewayConfig::fromArray(Fixtures::config(['LTC', 'DOGE']))->toSettings(Fixtures::STORE)->payCurrency);

        $this->expectException(\InvalidArgumentException::class);
        GatewayConfig::fromArray(Fixtures::config(['LTC']))->toSettings(Fixtures::STORE, 'BTC');
    }

    public function testTheLifetimeIsOptionalAndTypedInMinutes(): void
    {
        self::assertNull(GatewayConfig::fromArray(Fixtures::config())->expiresInSeconds);
        self::assertSame(3600, GatewayConfig::fromArray(Fixtures::config(['LTC'], ['expires_in_minutes' => '60']))->expiresInSeconds);
        self::assertSame(300, GatewayConfig::fromArray(Fixtures::config(['LTC'], ['expires_in_minutes' => ' 5 ']))->expiresInSeconds);
        self::assertSame(172800, GatewayConfig::fromArray(Fixtures::config(['LTC'], ['expires_in_minutes' => '2880']))->expiresInSeconds);
        self::assertSame([], GatewayConfig::problems(Fixtures::config(['LTC'], ['expires_in_minutes' => '2880'])));
    }

    /** An invalid stored lifetime is reported and never reaches a payment (it was a TypeError). */
    public function testAnInvalidLifetimeFallsBackToTheLiddieDefault(): void
    {
        foreach (['0', '2881', '1.5', '-1', 'abc', '99999999'] as $minutes) {
            self::assertNull(GatewayConfig::fromArray(Fixtures::config(['LTC'], ['expires_in_minutes' => $minutes]))->expiresInSeconds, $minutes);
        }
    }

    /** A config saved in seconds (up to 0.2.1) and not yet moved is read with the same rounding as the move. */
    public function testALegacySecondsLifetimeIsReadInWholeMinutes(): void
    {
        $legacy = static function (mixed $seconds): array {
            $config = Fixtures::config();
            unset($config[GatewayConfig::FIELD_EXPIRES_IN_MINUTES]);
            $config[GatewayConfig::LEGACY_FIELD_EXPIRES_IN] = $seconds;

            return $config;
        };

        self::assertSame(3600, GatewayConfig::fromArray($legacy('3600'))->expiresInSeconds);
        self::assertSame(120, GatewayConfig::fromArray($legacy('90'))->expiresInSeconds, 'Half a minute rounds up');
        self::assertSame(60, GatewayConfig::fromArray($legacy('89'))->expiresInSeconds);
        self::assertSame(172800, GatewayConfig::fromArray($legacy(172800))->expiresInSeconds);
        self::assertNull(GatewayConfig::fromArray($legacy(''))->expiresInSeconds);
        self::assertSame([], GatewayConfig::problems($legacy('3600')));

        foreach (['5', '172801', '3600.5', ' -60', 'x'] as $bad) {
            self::assertNull(GatewayConfig::fromArray($legacy($bad))->expiresInSeconds, $bad);
            self::assertContains('The payment lifetime must be between 1 and 2880 minutes, or empty for the Liddie default.', GatewayConfig::problems($legacy($bad)), $bad);
        }

        // Once the minutes field exists it wins over a seconds value left behind.
        $both = $legacy('3600');
        $both[GatewayConfig::FIELD_EXPIRES_IN_MINUTES] = '10';
        self::assertSame(600, GatewayConfig::fromArray($both)->expiresInSeconds);
    }

    public function testTheLifetimeProblemIsTheCoreSentence(): void
    {
        self::assertContains(\LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms::PAYMENT_LIFETIME_ERROR, GatewayConfig::problems(Fixtures::config(['LTC'], ['expires_in_minutes' => '0'])));
    }

    public function testLegacyMinutesConvertsOnlyAValidSecondsValue(): void
    {
        self::assertSame('60', GatewayConfig::legacyMinutes('3600'));
        self::assertSame('2', GatewayConfig::legacyMinutes(90));
        self::assertSame('', GatewayConfig::legacyMinutes(''));
        self::assertSame('', GatewayConfig::legacyMinutes('  '));
        self::assertNull(GatewayConfig::legacyMinutes('59'));
        self::assertNull(GatewayConfig::legacyMinutes('172801'));
        self::assertNull(GatewayConfig::legacyMinutes(null));
        self::assertNull(GatewayConfig::legacyMinutes(['3600']));
        self::assertNull(GatewayConfig::legacyMinutes(3600.0));
    }

    public function testSecretsNeverLeakThroughDumpsOrSerialization(): void
    {
        $config = GatewayConfig::fromArray(Fixtures::config());

        $dump = print_r($config, true) . var_export($config->__debugInfo(), true);
        ob_start();
        var_dump($config);
        $dump .= (string) ob_get_clean();

        self::assertStringNotContainsString(Fixtures::API_KEY, $dump);
        self::assertStringNotContainsString(Fixtures::SECRET, $dump);
        $this->expectException(\LogicException::class);
        serialize($config);
    }
}
