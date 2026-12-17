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
        yield 'lifetime out of range' => [['expires_in' => '5'], 'between 60 and 172800'];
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

    public function testTheLifetimeIsOptional(): void
    {
        self::assertNull(GatewayConfig::fromArray(Fixtures::config())->expiresInSeconds);
        self::assertSame(3600, GatewayConfig::fromArray(Fixtures::config(['LTC'], ['expires_in' => '3600']))->expiresInSeconds);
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
