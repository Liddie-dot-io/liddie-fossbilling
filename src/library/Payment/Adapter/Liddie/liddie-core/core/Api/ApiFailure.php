<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api;

/**
 * A classified failure of a Liddie call. The message is safe for logs and for the
 * merchant's admin screen: it never contains the key, the secret, a request body or a
 * provider name. It is never shown to the payer.
 */
final class ApiFailure extends \RuntimeException
{
    public function __construct(
        public readonly ApiFailureKind $kind,
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorCode = null,
        ?\Throwable $previous = null,
        /**
         * The API's error object (`error` of the body) when it answered one, for the coded
         * refusals whose figures the caller may use (AMOUNT_BELOW_MINIMUM: minimumAmount,
         * minimumCurrency, minimumUsd). Untrusted: every reader validates each field.
         *
         * @var array<array-key, mixed>
         */
        public readonly array $errorDetails = [],
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }
}
