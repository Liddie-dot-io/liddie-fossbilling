<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port;

/**
 * Optional capability of an OrderStore: keep one short text per order, the last confirmed
 * state of its latest Liddie payment (Domain\PaymentSnapshot::toJson(), about 200 bytes,
 * never more than PaymentSnapshot::MAX_JSON_BYTES). Order meta or a column is enough; the
 * core writes it whenever it applies a read-back and reads it back only to DISPLAY the last
 * confirmed status and figures when Liddie cannot be read (return page, admin order panel).
 *
 * It is never used to decide money, so no compare-and-set is needed: the last write wins.
 * The core treats the text it reads back as untrusted (a malformed or foreign value is
 * ignored). A store that cannot answer may throw; the core logs it and shows no figures.
 */
interface StoresPaymentSnapshots
{
    /** Replace the order's stored snapshot text. */
    public function saveLiddieSnapshot(string $orderId, string $snapshot): void;

    /** The order's stored snapshot text, or null when there is none. */
    public function loadLiddieSnapshot(string $orderId): ?string;
}
