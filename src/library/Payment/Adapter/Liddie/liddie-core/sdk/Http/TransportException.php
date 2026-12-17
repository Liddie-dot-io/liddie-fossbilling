<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\Http;

/**
 * A network failure or timeout, raised before any HTTP status was received.
 */
final class TransportException extends \RuntimeException
{
}
