<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Settings;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\StoreId;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;

/**
 * Validates the admin form. Unknown fields are ignored; every value is checked for type
 * and shape; a masked or empty key or secret keeps the stored one. The store id is
 * never taken from the form.
 */
final class SettingsValidator
{
    public const FIELD_ENABLED = 'enabled';
    public const FIELD_ENVIRONMENT = 'environment';
    public const FIELD_API_KEY = 'api_key';
    public const FIELD_WEBHOOK_SECRET = 'webhook_secret';
    public const FIELD_PAY_CURRENCY = 'pay_currency';
    public const FIELD_EXPIRES_IN = 'expires_in';
    /**
     * The payment lifetime as the merchant types it, in whole minutes (PaymentLifetime). When
     * the input has this key it wins over FIELD_EXPIRES_IN (seconds, kept for adapters that
     * convert themselves).
     */
    public const FIELD_EXPIRES_IN_MINUTES = 'expires_in_minutes';

    /**
     * @param array<array-key, mixed> $input Submitted form values (already CSRF- and permission-checked by the adapter).
     */
    public static function validate(array $input, ?Settings $current): ValidationResult
    {
        $errors = [];

        $environment = Environment::tryFrom(self::string($input, self::FIELD_ENVIRONMENT) ?? '');
        if ($environment === null) {
            $errors[self::FIELD_ENVIRONMENT] = 'Choose sandbox or production.';
            $environment = $current !== null ? $current->environment : Environment::Sandbox;
        }

        $apiKey = self::secret($input, self::FIELD_API_KEY, $current?->apiKey() ?? '', $current !== null && $current->environment === $environment);
        if ($apiKey === null) {
            $errors[self::FIELD_API_KEY] = 'The API key must be text.';
            $apiKey = '';
        } elseif ($apiKey !== '') {
            try {
                ApiFactory::assertKeyShape($environment, $apiKey);
            } catch (ApiFailure $e) {
                $errors[self::FIELD_API_KEY] = $e->getMessage() . '.';
            }
        }

        $secret = self::secret($input, self::FIELD_WEBHOOK_SECRET, $current?->webhookSecret() ?? '', $current !== null && $current->environment === $environment);
        if ($secret === null || ($secret !== '' && preg_match('/^[0-9a-fA-F]{64}$/D', $secret) !== 1)) {
            $errors[self::FIELD_WEBHOOK_SECRET] = 'The webhook signing secret is the 64-character hexadecimal value shown once in the Liddie dashboard (Webhooks).';
            $secret = '';
        }

        $enabled = self::bool($input[self::FIELD_ENABLED] ?? false);
        if ($enabled && ($apiKey === '' || $secret === '')) {
            $errors[self::FIELD_ENABLED] = 'Enter the API key and the webhook signing secret before enabling the payment method.';
        }

        $payCurrency = strtoupper(trim(self::string($input, self::FIELD_PAY_CURRENCY) ?? ''));
        if ($payCurrency !== '' && preg_match('/^[A-Z0-9_]{2,20}$/D', $payCurrency) !== 1) {
            $errors[self::FIELD_PAY_CURRENCY] = 'Use a Liddie currency ticker such as USDT_TRC20, or leave it empty to let the payer choose.';
        }

        $expiresRaw = trim(self::string($input, self::FIELD_EXPIRES_IN) ?? '');
        $expiresIn = null;
        if (\array_key_exists(self::FIELD_EXPIRES_IN_MINUTES, $input)) {
            $seconds = PaymentLifetime::formToSeconds($input[self::FIELD_EXPIRES_IN_MINUTES]);
            if ($seconds === null) {
                $errors[self::FIELD_EXPIRES_IN_MINUTES] = Terms::PAYMENT_LIFETIME_ERROR;
                $expiresRaw = '';
            } else {
                $expiresRaw = $seconds;
            }
        }
        if ($expiresRaw !== '') {
            if (preg_match('/^\d{1,6}$/D', $expiresRaw) !== 1 || (int) $expiresRaw < Settings::MIN_EXPIRES_IN || (int) $expiresRaw > Settings::MAX_EXPIRES_IN) {
                $errors[self::FIELD_EXPIRES_IN] = 'The payment lifetime must be between 60 and 172800 seconds, or empty for the Liddie default.';
            } else {
                $expiresIn = (int) $expiresRaw;
            }
        }

        if ($errors !== []) {
            return new ValidationResult(null, $errors);
        }
        $storeId = $current !== null && StoreId::isValid($current->storeId) ? $current->storeId : StoreId::generate();

        return new ValidationResult(
            new Settings($enabled, $environment, $apiKey, $secret, $storeId, $payCurrency === '' ? null : $payCurrency, $expiresIn),
            [],
        );
    }

    /**
     * The submitted secret, the stored one when the field was left masked/empty, or null
     * when the value is not a string. Switching environment never carries the old key over.
     *
     * @param array<array-key, mixed> $input
     */
    private static function secret(array $input, string $field, #[\SensitiveParameter] string $stored, bool $sameEnvironment): ?string
    {
        $value = $input[$field] ?? '';
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (SecretMask::isUnchanged($value)) {
            return $sameEnvironment ? $stored : '';
        }

        return $value;
    }

    /** @param array<array-key, mixed> $input */
    private static function string(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if (\is_int($value)) {
            return (string) $value;
        }

        return \is_string($value) ? $value : null;
    }

    private static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || (\is_string($value) && \in_array(strtolower($value), ['1', 'yes', 'on', 'true'], true));
    }
}
