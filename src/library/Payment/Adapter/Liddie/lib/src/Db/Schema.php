<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Db;

/**
 * The adapter's own tables. FOSSBilling has no install hook for payment adapters, so the
 * schema is created on first use (CREATE TABLE IF NOT EXISTS, once per request) and by the
 * Liddie module's install(). The tables are never dropped automatically: they are the
 * audit trail of which Liddie payment paid which invoice.
 *
 * - liddie_invoice: one row per invoice that started a Liddie payment. `state` is the
 *   adapter's own payment state; the move to "paid" is a single conditional UPDATE.
 * - liddie_payment: the Liddie payment ids attached to each invoice, oldest first.
 * - liddie_event:   keys of merchant notes already written (each note appears once).
 * - liddie_note:    private merchant notes, shown in the Liddie admin page.
 * - liddie_meta:    the per-install store id.
 */
final class Schema
{
    public const TABLES = ['liddie_invoice', 'liddie_payment', 'liddie_event', 'liddie_note', 'liddie_meta'];

    /** @var \WeakMap<Database, true>|null */
    private static ?\WeakMap $ensured = null;

    public static function ensure(Database $db): void
    {
        self::$ensured ??= new \WeakMap();
        if (isset(self::$ensured[$db])) {
            return;
        }
        foreach (self::statements($db->driver()) as $sql) {
            $db->execute($sql);
        }
        self::$ensured[$db] = true;
    }

    /**
     * @param Database::MYSQL|Database::SQLITE $driver
     * @return list<string>
     */
    public static function statements(string $driver): array
    {
        if ($driver === Database::SQLITE) {
            return [
                'CREATE TABLE IF NOT EXISTS liddie_invoice (invoice_id INTEGER NOT NULL PRIMARY KEY, gateway_id INTEGER NULL, state TEXT NOT NULL DEFAULT \'pending\', paid_by_payment_id TEXT NULL, paid_transitions INTEGER NOT NULL DEFAULT 0, needs_review INTEGER NOT NULL DEFAULT 0, fulfilment TEXT NOT NULL DEFAULT \'none\', fb_transaction_id INTEGER NULL, checked_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)',
                'CREATE TABLE IF NOT EXISTS liddie_payment (id INTEGER PRIMARY KEY AUTOINCREMENT, payment_id TEXT NOT NULL UNIQUE, invoice_id INTEGER NOT NULL, created_at TEXT NOT NULL)',
                'CREATE TABLE IF NOT EXISTS liddie_event (event_key TEXT NOT NULL PRIMARY KEY, created_at TEXT NOT NULL)',
                'CREATE TABLE IF NOT EXISTS liddie_note (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INTEGER NOT NULL, note TEXT NOT NULL, created_at TEXT NOT NULL)',
                'CREATE TABLE IF NOT EXISTS liddie_meta (name TEXT NOT NULL PRIMARY KEY, value TEXT NOT NULL)',
            ];
        }

        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        return [
            "CREATE TABLE IF NOT EXISTS liddie_invoice (
                invoice_id BIGINT UNSIGNED NOT NULL,
                gateway_id BIGINT UNSIGNED NULL,
                state VARCHAR(16) NOT NULL DEFAULT 'pending',
                paid_by_payment_id CHAR(24) NULL,
                paid_transitions INT UNSIGNED NOT NULL DEFAULT 0,
                needs_review TINYINT(1) NOT NULL DEFAULT 0,
                fulfilment VARCHAR(8) NOT NULL DEFAULT 'none',
                fb_transaction_id BIGINT UNSIGNED NULL,
                checked_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (invoice_id),
                KEY liddie_invoice_state_checked (state, checked_at),
                KEY liddie_invoice_fulfilment (fulfilment)
            ) $options",
            "CREATE TABLE IF NOT EXISTS liddie_payment (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                payment_id CHAR(24) NOT NULL,
                invoice_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY liddie_payment_payment (payment_id),
                KEY liddie_payment_invoice (invoice_id, id)
            ) $options",
            "CREATE TABLE IF NOT EXISTS liddie_event (
                event_key VARCHAR(200) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (event_key)
            ) $options",
            "CREATE TABLE IF NOT EXISTS liddie_note (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                invoice_id BIGINT UNSIGNED NOT NULL,
                note TEXT NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY liddie_note_invoice (invoice_id, id)
            ) $options",
            "CREATE TABLE IF NOT EXISTS liddie_meta (
                name VARCHAR(64) NOT NULL,
                value VARCHAR(255) NOT NULL,
                PRIMARY KEY (name)
            ) $options",
        ];
    }
}
