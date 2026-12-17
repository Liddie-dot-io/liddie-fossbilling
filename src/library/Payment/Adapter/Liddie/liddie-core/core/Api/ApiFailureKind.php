<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api;

/**
 * Why a call to Liddie failed. Retryable kinds are worth trying again later (the
 * webhook answers 503 so Liddie retries, the reconcile picks the order up again).
 */
enum ApiFailureKind: string
{
    /** No API key configured. */
    case MissingKey = 'missing_key';
    /** The key has the wrong shape (spaces, hidden characters, truncated). */
    case MalformedKey = 'malformed_key';
    /** A lid_live_ key in sandbox mode or a lid_test_ key in production mode. */
    case WrongEnvironment = 'wrong_environment';
    /** 401: the key was rejected (revoked, expired or from another account). */
    case BadKey = 'bad_key';
    /** 403 with an API error body: missing scope, IP not allowed, inactive merchant. */
    case Forbidden = 'forbidden';
    /** 403 without an API body: the edge (bot protection) challenged the request. */
    case EdgeChallenge = 'edge_challenge';
    /** 429 after the client's own retries. */
    case RateLimited = 'rate_limited';
    /** 404: unknown payment, or a payment of another merchant. */
    case NotFound = 'not_found';
    /** 409: for example DISPLAY_CURRENCY_CHANGED, or an idempotency conflict. */
    case Conflict = 'conflict';
    /** 400/422: the request was refused as invalid. */
    case InvalidRequest = 'invalid_request';
    /** 5xx after retries. */
    case ServiceUnavailable = 'service_unavailable';
    /** No HTTP answer: DNS, TLS, connection or timeout. */
    case Network = 'network';
    /** The request was refused locally before sending (invalid amount or option). */
    case LocalValidation = 'local_validation';
    /** A 2xx answer whose body does not have the expected shape. */
    case UnexpectedResponse = 'unexpected_response';

    public function isRetryable(): bool
    {
        return match ($this) {
            self::EdgeChallenge, self::RateLimited, self::ServiceUnavailable, self::Network, self::UnexpectedResponse => true,
            default => false,
        };
    }

    /** A configuration problem the merchant must fix in the settings. */
    public function isConfiguration(): bool
    {
        return match ($this) {
            self::MissingKey, self::MalformedKey, self::WrongEnvironment, self::BadKey, self::Forbidden => true,
            default => false,
        };
    }
}
