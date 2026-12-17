<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

/**
 * Validated plugin settings. Build them with SettingsValidator; adapters persist the
 * fields and rebuild the object through SettingsStore::load().
 *
 * The API key and the webhook secret never leave the server: they are hidden from
 * var_dump(), print_r(), var_export() and serialize().
 */
final class Settings
{
    /** Liddie accepts invoice lifetimes from 60 seconds to 48 hours. */
    public const MIN_EXPIRES_IN = 60;
    public const MAX_EXPIRES_IN = 172_800;

    /** @var \WeakMap<self, array{apiKey: string, webhookSecret: string}>|null */
    private static ?\WeakMap $secrets = null;

    /**
     * @param string $storeId Random per-install id (see StoreId::generate()); binds payments to this store.
     * @param string|null $payCurrency Ticker the payer must use (for example USDT_TRC20); null lets the payer choose.
     * @param int|null $expiresInSeconds Invoice lifetime; null uses the Liddie default.
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly Environment $environment,
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] string $webhookSecret,
        public readonly string $storeId,
        public readonly ?string $payCurrency = null,
        public readonly ?int $expiresInSeconds = null,
    ) {
        if (!StoreId::isValid($storeId)) {
            throw new \InvalidArgumentException('storeId must be 8-64 characters of a-z, 0-9 and -');
        }
        if ($payCurrency !== null && preg_match('/^[A-Z0-9_]{2,20}$/D', $payCurrency) !== 1) {
            throw new \InvalidArgumentException('payCurrency must be an upper-case Liddie ticker');
        }
        if ($expiresInSeconds !== null && ($expiresInSeconds < self::MIN_EXPIRES_IN || $expiresInSeconds > self::MAX_EXPIRES_IN)) {
            throw new \InvalidArgumentException('expiresInSeconds must be between 60 and 172800');
        }
        self::$secrets ??= new \WeakMap();
        self::$secrets[$this] = ['apiKey' => $apiKey, 'webhookSecret' => $webhookSecret];
    }

    public function apiKey(): string
    {
        return self::$secrets[$this]['apiKey'] ?? '';
    }

    public function webhookSecret(): string
    {
        return self::$secrets[$this]['webhookSecret'] ?? '';
    }

    /** True when the gateway may be offered at checkout. */
    public function isReady(): bool
    {
        return $this->enabled && $this->apiKey() !== '' && $this->webhookSecret() !== '';
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'enabled' => $this->enabled,
            'environment' => $this->environment->value,
            'apiKey' => '<redacted>',
            'webhookSecret' => '<redacted>',
            'storeId' => $this->storeId,
            'payCurrency' => $this->payCurrency,
            'expiresInSeconds' => $this->expiresInSeconds,
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Settings cannot be serialized; persist the fields through your SettingsStore');
    }

    public function __clone()
    {
        throw new \LogicException('Settings cannot be cloned');
    }
}
