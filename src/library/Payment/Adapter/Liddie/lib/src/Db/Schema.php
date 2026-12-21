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
 * - liddie_meta:    the per-install store id and store-level alerts.
 *
 * Columns added after 0.1.0 are added to existing installs by ensure() (COLUMNS).
 */
final class Schema
{
    public const TABLES = ['liddie_invoice', 'liddie_payment', 'liddie_event', 'liddie_note', 'liddie_meta'];

    /** @var \WeakMap<Database, true>|null */
    private static ?\WeakMap $ensured = null;

    public static function ensure(Database $db): void
    {
        $ensured = self::$ensured ??= new \WeakMap();
        if (isset($ensured[$db])) {
            return;
        }
        foreach (self::statements($db->driver()) as $sql) {
            $db->execute($sql);
        }
        self::addMissingColumns($db);
        self::widenMetaValue($db);
        $ensured[$db] = true;
    }

    /**
     * liddie_invoice columns added after the first release, with their SQL types:
     * - paid_amount / paid_currency: the invoice total and currency the settling payment was
     *   verified against when the invoice moved to paid. The credit is refused if they changed.
     * - return_checked_at: the last read-back triggered by the payer return URL (throttle).
     * - liddie_snapshot (0.2.2): the last confirmed state of the invoice's latest Liddie payment
     *   (core Domain\PaymentSnapshot JSON, about 200 bytes). Display only: shown when Liddie
     *   cannot be read, never used to decide money.
     *
     * @var array<string, array{mysql: string, sqlite: string}>
     */
    public const COLUMNS = [
        'paid_amount' => ['mysql' => 'VARCHAR(24) NULL', 'sqlite' => 'TEXT NULL'],
        'paid_currency' => ['mysql' => 'CHAR(3) NULL', 'sqlite' => 'TEXT NULL'],
        'return_checked_at' => ['mysql' => 'DATETIME NULL', 'sqlite' => 'TEXT NULL'],
        'liddie_snapshot' => ['mysql' => 'TEXT NULL', 'sqlite' => 'TEXT NULL'],
    ];

    private static function addMissingColumns(Database $db): void
    {
        $existing = self::invoiceColumns($db);
        foreach (self::COLUMNS as $name => $types) {
            if (isset($existing[$name])) {
                continue;
            }
            try {
                $db->execute('ALTER TABLE liddie_invoice ADD COLUMN ' . $name . ' ' . $types[$db->driver()]);
            } catch (\Throwable $e) {
                // A concurrent request may have added it first; anything else is a real failure.
                if (!isset(self::invoiceColumns($db)[$name])) {
                    throw new \RuntimeException('Could not add the column ' . $name . ' to liddie_invoice', 0, $e);
                }
            }
        }
    }

    /**
     * 0.1.2: liddie_meta.value holds the cached minimum payments (JSON, a few hundred bytes),
     * so installs from 0.1.0 and 0.1.1 move from VARCHAR(255) to TEXT. Idempotent.
     */
    private static function widenMetaValue(Database $db): void
    {
        if ($db->driver() !== Database::MYSQL) {
            return;
        }
        foreach ($db->fetchAll('SHOW COLUMNS FROM liddie_meta') as $row) {
            $type = $row['Type'] ?? $row['type'] ?? null;
            if (($row['Field'] ?? null) === 'value' && \is_string($type) && str_starts_with(strtolower($type), 'varchar')) {
                $db->execute('ALTER TABLE liddie_meta MODIFY value TEXT NOT NULL');
            }
        }
    }

    /** @return array<string, true> */
    private static function invoiceColumns(Database $db): array
    {
        $rows = $db->driver() === Database::SQLITE
            ? $db->fetchAll('PRAGMA table_info(liddie_invoice)')
            : $db->fetchAll('SHOW COLUMNS FROM liddie_invoice');
        $columns = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['Field'] ?? null;
            if (\is_string($name)) {
                $columns[$name] = true;
            }
        }

        return $columns;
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
                value TEXT NOT NULL,
                PRIMARY KEY (name)
            ) $options",
        ];
    }
}
