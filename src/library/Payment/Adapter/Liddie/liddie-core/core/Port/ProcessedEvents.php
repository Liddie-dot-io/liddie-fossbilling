<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

/**
 * A small durable set of keys, used to write each merchant note once even when a
 * webhook is retried or the reconcile sees the same state again, and to remember that a
 * payment once showed money received (see has()). Money state is guarded by OrderStore's
 * compare-and-set, never by this set: a marker here can only hold an order, never pay it.
 *
 * Implementations: a table with a UNIQUE key (INSERT IGNORE) or the order's own meta.
 * Keys are at most 200 printable ASCII characters.
 */
interface ProcessedEvents
{
    /**
     * Record the key.
     *
     * @return bool true if the key was new, false if it was already recorded.
     */
    public function remember(string $key): bool;

    /**
     * Whether the key is recorded, without recording it. The core asks it for the durable
     * "money was received for this payment" marker, so an ended payment whose later read-back
     * lost the amount is never treated as a clean end. A store that cannot answer must throw,
     * never return false.
     */
    public function has(string $key): bool;

    /** Remove a key recorded by remember() whose note could not be written, so a retry writes it. */
    public function forget(string $key): void;
}
