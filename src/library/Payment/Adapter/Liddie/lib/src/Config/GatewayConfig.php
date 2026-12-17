<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Config;

use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Settings\PaymentLifetime;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Settings\SettingsValidator;

/**
 * The Liddie gateway configuration as FOSSBilling stores it (pay_gateway.config plus the
 * gateway's native "test mode" switch, which selects the sandbox).
 *
 * The keys and signing secrets are read here and passed to the core; they are never
 * rendered (FOSSBilling's own form masks `secret` fields) and never logged.
 */
final class GatewayConfig
{
    public const FIELD_API_KEY = 'api_key';
    public const FIELD_WEBHOOK_SECRET = 'webhook_secret';
    public const FIELD_TEST_API_KEY = 'test_api_key';
    public const FIELD_TEST_WEBHOOK_SECRET = 'test_webhook_secret';
    public const FIELD_PAY_CURRENCIES = 'pay_currencies';
    /**
     * The payment lifetime the merchant types, in minutes (1 to 2880; empty for the Liddie
     * default). Sent to Liddie in seconds.
     */
    public const FIELD_EXPIRES_IN_MINUTES = SettingsValidator::FIELD_EXPIRES_IN_MINUTES;

    /**
     * The payment lifetime in seconds, as releases up to 0.2.1 stored it. Read only while
     * the minutes field is absent (LifetimeMinutes moves it to that field once), rounded to
     * whole minutes like every other Liddie plugin.
     */
    public const LEGACY_FIELD_EXPIRES_IN = 'expires_in';

    public const SECRET_FIELDS = [self::FIELD_API_KEY, self::FIELD_WEBHOOK_SECRET, self::FIELD_TEST_API_KEY, self::FIELD_TEST_WEBHOOK_SECRET];

    /**
     * @param list<string> $payCurrencies Tickers offered to the payer, in display order; empty lets the payer choose on the Liddie checkout.
     */
    private function __construct(
        public readonly Environment $environment,
        #[\SensitiveParameter] private readonly string $apiKey,
        #[\SensitiveParameter] private readonly string $webhookSecret,
        public readonly array $payCurrencies,
        public readonly ?int $expiresInSeconds,
        public readonly int $gatewayId,
    ) {
    }

    /**
     * @param array<array-key, mixed> $config The adapter config FOSSBilling passes to the adapter constructor.
     */
    public static function fromArray(array $config): self
    {
        $sandbox = self::bool($config['test_mode'] ?? false);
        $environment = $sandbox ? Environment::Sandbox : Environment::Production;
        $key = self::string($config[$sandbox ? self::FIELD_TEST_API_KEY : self::FIELD_API_KEY] ?? '');
        $secret = self::string($config[$sandbox ? self::FIELD_TEST_WEBHOOK_SECRET : self::FIELD_WEBHOOK_SECRET] ?? '');

        $currencies = [];
        $raw = $config[self::FIELD_PAY_CURRENCIES] ?? [];
        if (\is_string($raw)) {
            $raw = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (\is_array($raw)) {
            foreach ($raw as $ticker) {
                $ticker = \is_string($ticker) ? strtoupper(trim($ticker)) : '';
                if (CoinCatalogue::isKnown($ticker) && !\in_array($ticker, $currencies, true)) {
                    $currencies[] = $ticker;
                }
            }
        }

        // An invalid stored lifetime is a problem (problems()); the payment uses the Liddie default.
        $expires = self::lifetime($config);
        $expires = $expires === false ? null : $expires;
        $gatewayId = $config['gateway_id'] ?? 0;

        return new self($environment, $key, $secret, $currencies, $expires, \is_int($gatewayId) || (\is_string($gatewayId) && ctype_digit($gatewayId)) ? (int) $gatewayId : 0);
    }

    /**
     * Merchant-facing problems with the configuration for the selected mode, in English
     * (the adapter passes them through FOSSBilling's translation). Empty when usable.
     *
     * @param array<array-key, mixed> $config
     * @return list<string>
     */
    public static function problems(array $config): array
    {
        $parsed = self::fromArray($config);
        $problems = [];
        if ($parsed->apiKey === '') {
            $problems[] = $parsed->environment === Environment::Sandbox
                ? 'Enter the sandbox API key (lid_test_...), or turn off Enable Test Mode.'
                : 'Enter the live API key (lid_live_...), or turn on Enable Test Mode.';
        } else {
            try {
                ApiFactory::assertKeyShape($parsed->environment, $parsed->apiKey);
            } catch (ApiFailure $e) {
                // In FOSSBilling's own words (Enable Test Mode), not the core's generic "environment".
                $problems[] = match ($e->kind) {
                    ApiFailureKind::WrongEnvironment => $parsed->environment === Environment::Sandbox
                        ? 'The sandbox API key field holds a live key (lid_live_...). Enable Test Mode is on: paste a lid_test_ key.'
                        : 'The live API key field holds a sandbox key (lid_test_...). Enable Test Mode is off: paste a lid_live_ key.',
                    default => $parsed->environment === Environment::Sandbox
                        ? 'The sandbox API key is malformed: it must start with lid_test_ and contain no spaces or hidden characters.'
                        : 'The live API key is malformed: it must start with lid_live_ and contain no spaces or hidden characters.',
                };
            }
        }
        if ($parsed->webhookSecret === '') {
            $problems[] = 'Enter the webhook signing secret shown in the Liddie dashboard (Webhooks).';
        } elseif (preg_match('/^[0-9a-fA-F]{64}$/D', $parsed->webhookSecret) !== 1) {
            $problems[] = 'The webhook signing secret is the 64-character hexadecimal value shown once in the Liddie dashboard (Webhooks).';
        }
        if (self::lifetime($config) === false) {
            // Core Terms::PAYMENT_LIFETIME_ERROR (ConfigTest asserts it).
            $problems[] = 'The payment lifetime must be between 1 and 2880 minutes, or empty for the Liddie default.';
        }

        return $problems;
    }

    public function apiKey(): string
    {
        return $this->apiKey;
    }

    public function webhookSecret(): string
    {
        return $this->webhookSecret;
    }

    public function isComplete(): bool
    {
        return $this->apiKey !== '' && $this->webhookSecret !== '';
    }

    /** The core settings for one request; $payCurrency is the coin the payer picked, if any. */
    public function toSettings(string $storeId, ?string $payCurrency = null): Settings
    {
        if ($payCurrency !== null && !\in_array($payCurrency, $this->payCurrencies, true)) {
            throw new \InvalidArgumentException('The selected currency is not offered by this store');
        }
        if ($payCurrency === null && \count($this->payCurrencies) === 1) {
            $payCurrency = $this->payCurrencies[0];
        }

        return new Settings(true, $this->environment, $this->apiKey, $this->webhookSecret, $storeId, $payCurrency, $this->expiresInSeconds);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'environment' => $this->environment->value,
            'apiKey' => '<redacted>',
            'webhookSecret' => '<redacted>',
            'payCurrencies' => $this->payCurrencies,
            'expiresInSeconds' => $this->expiresInSeconds,
            'gatewayId' => $this->gatewayId,
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('GatewayConfig cannot be serialized');
    }

    /**
     * The legacy seconds value converted to the minutes the form shows, as a string ('' for
     * the Liddie default), or null when it is not a valid lifetime and must stay as it is.
     */
    public static function legacyMinutes(mixed $seconds): ?string
    {
        $raw = \is_string($seconds) || \is_int($seconds) ? trim((string) $seconds) : null;
        if ($raw === '') {
            return '';
        }
        if ($raw === null || preg_match('/^\d{2,6}$/D', $raw) !== 1 || (int) $raw < Settings::MIN_EXPIRES_IN || (int) $raw > Settings::MAX_EXPIRES_IN) {
            return null;
        }
        $minutes = PaymentLifetime::toMinutes((int) $raw);

        return $minutes === null ? null : (string) $minutes;
    }

    /**
     * The lifetime in seconds: null for the Liddie default, false when the stored value is
     * not a valid lifetime (a problem for the merchant; the payment then uses the default).
     *
     * @param array<array-key, mixed> $config
     */
    private static function lifetime(array $config): int|false|null
    {
        if (\array_key_exists(self::FIELD_EXPIRES_IN_MINUTES, $config)) {
            $minutes = $config[self::FIELD_EXPIRES_IN_MINUTES];
            $seconds = PaymentLifetime::formToSeconds($minutes ?? '');
            if ($seconds === null) {
                return false;
            }

            return $seconds === '' ? null : (int) $seconds;
        }
        if (!\array_key_exists(self::LEGACY_FIELD_EXPIRES_IN, $config)) {
            return null;
        }
        $minutes = self::legacyMinutes($config[self::LEGACY_FIELD_EXPIRES_IN]);
        if ($minutes === null) {
            return false;
        }

        return $minutes === '' ? null : PaymentLifetime::toSeconds((int) $minutes);
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }

    private static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || (\is_string($value) && \in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true));
    }
}
