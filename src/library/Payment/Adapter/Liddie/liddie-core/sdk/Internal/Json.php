<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\Internal;

/**
 * JSON helpers shared by the client and the webhook verifier.
 *
 * @internal Not part of the public API; may change without notice.
 */
final class Json
{
    /**
     * True when a decoded value is a JSON object (an associative array, or an empty one).
     *
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    public static function isObject(mixed $value): bool
    {
        return \is_array($value) && ($value === [] || !array_is_list($value));
    }
}
