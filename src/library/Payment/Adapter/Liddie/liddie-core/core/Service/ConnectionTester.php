<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

/**
 * The admin "Test connection" action: one authenticated read with the key being
 * configured, classified into a precise, safe status.
 */
final class ConnectionTester
{
    public function __construct(
        private readonly ApiFactory $factory,
        private readonly Logger $logger,
    ) {
    }

    public function test(Environment $environment, #[\SensitiveParameter] string $apiKey, #[\SensitiveParameter] string $webhookSecret): ConnectionReport
    {
        $secretState = match (true) {
            $webhookSecret === '' => ConnectionReport::SECRET_MISSING,
            preg_match('/^[0-9a-fA-F]{64}$/D', $webhookSecret) !== 1 => ConnectionReport::SECRET_MALFORMED,
            default => ConnectionReport::SECRET_PRESENT,
        };
        try {
            $this->factory->createFor($environment, $apiKey)->probe();
        } catch (ApiFailure $e) {
            $status = self::statusFor($e->kind);
            $this->logger->log('warning', 'Connection test failed: ' . $e->getMessage(), ['kind' => $e->kind->value, 'httpStatus' => $e->httpStatus]);

            return new ConnectionReport($status, self::detailFor($status, $environment), $e->httpStatus, $secretState);
        }

        return new ConnectionReport(ConnectionStatus::Ok, self::detailFor(ConnectionStatus::Ok, $environment), 200, $secretState);
    }

    public static function statusFor(ApiFailureKind $kind): ConnectionStatus
    {
        return match ($kind) {
            ApiFailureKind::MissingKey => ConnectionStatus::MissingKey,
            ApiFailureKind::MalformedKey, ApiFailureKind::LocalValidation => ConnectionStatus::MalformedKey,
            ApiFailureKind::WrongEnvironment => ConnectionStatus::WrongEnvironment,
            ApiFailureKind::BadKey => ConnectionStatus::BadKey,
            ApiFailureKind::Forbidden => ConnectionStatus::InsufficientPermissions,
            ApiFailureKind::EdgeChallenge => ConnectionStatus::EdgeChallenge,
            ApiFailureKind::RateLimited => ConnectionStatus::RateLimited,
            ApiFailureKind::Network => ConnectionStatus::Network,
            ApiFailureKind::ServiceUnavailable => ConnectionStatus::ServiceUnavailable,
            ApiFailureKind::NotFound, ApiFailureKind::Conflict, ApiFailureKind::InvalidRequest, ApiFailureKind::UnexpectedResponse => ConnectionStatus::Unexpected,
        };
    }

    public static function detailFor(ConnectionStatus $status, Environment $environment): string
    {
        return match ($status) {
            ConnectionStatus::Ok => sprintf('Connected to Liddie (%s). The API key is valid and can read payments.', $environment->value),
            ConnectionStatus::MissingKey => 'Enter your Liddie API key.',
            ConnectionStatus::MalformedKey => sprintf('The API key is malformed. It must start with %s and contain no spaces or hidden characters.', $environment->keyPrefix()),
            ConnectionStatus::WrongEnvironment => sprintf('This key belongs to the other environment. In %s mode use a key that starts with %s.', $environment->value, $environment->keyPrefix()),
            ConnectionStatus::BadKey => 'Liddie rejected the API key. It may be revoked, expired or from another account; create a new key in the Liddie dashboard.',
            ConnectionStatus::InsufficientPermissions => 'Liddie refused the request. Give the key the payments:read and payments:create permissions and check its IP allowlist.',
            ConnectionStatus::EdgeChallenge => 'The request was stopped by the network protection in front of Liddie, not by Liddie itself. Wait a few minutes and try again; if it persists, contact Liddie support with your server IP address.',
            ConnectionStatus::RateLimited => 'Too many requests to Liddie right now. Wait a minute and try again.',
            ConnectionStatus::Network => 'Liddie could not be reached from this server (network, DNS, TLS or timeout). Check outbound HTTPS access.',
            ConnectionStatus::ServiceUnavailable => 'Liddie is temporarily unavailable. Try again in a few minutes.',
            ConnectionStatus::Unexpected => 'Liddie answered in an unexpected way. Try again; if it persists, contact Liddie support.',
        };
    }
}
