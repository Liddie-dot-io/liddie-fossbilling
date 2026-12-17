<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Cache;

/**
 * A per-process cache: the fallback for a platform without a shared cache (each request
 * then reads the minimums at most once) and the default in tests. It ignores the TTL on
 * purpose; the core never relies on a backend to expire values.
 */
final class InMemoryCache implements Cache
{
    /** @var array<string, string> */
    private array $values = [];

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, string $value, int $ttlSeconds): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
    }
}
