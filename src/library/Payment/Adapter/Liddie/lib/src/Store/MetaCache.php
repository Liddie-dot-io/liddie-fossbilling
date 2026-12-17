<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Store;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Cache;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

/**
 * The core's cache port (published minimums, figures learned from refusals) on the
 * adapter's liddie_meta table, so every PHP process of the store shares one copy.
 *
 * The core stamps and re-validates every value it reads (Port\Cache), so the TTL is not
 * enforced here. Display data only: a failed read or write is logged and counts as a miss,
 * never a broken payment page.
 */
final class MetaCache implements Cache
{
    /** Core cache keys are short hashes ("liddie_min_" + 32 hex); anything else is refused. */
    private const KEY = '/^liddie_[a-z]{1,12}_[a-f0-9]{16,64}$/D';

    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger,
    ) {
        Schema::ensure($db);
    }

    public function get(string $key): ?string
    {
        if (preg_match(self::KEY, $key) !== 1) {
            return null;
        }
        try {
            $row = $this->db->fetchRow('SELECT value FROM liddie_meta WHERE name = ?', [$key]);
        } catch (\PDOException | \RuntimeException $e) {
            $this->logger->log('warning', 'Could not read the Liddie cache', ['exception' => $e::class]);

            return null;
        }

        return $row === null ? null : Row::str($row['value'] ?? null);
    }

    public function set(string $key, string $value, int $ttlSeconds): void
    {
        if (preg_match(self::KEY, $key) !== 1) {
            return;
        }
        try {
            if ($this->db->execute('UPDATE liddie_meta SET value = ? WHERE name = ?', [$value, $key]) === 0) {
                $this->db->execute($this->db->insertIgnore() . ' INTO liddie_meta (name, value) VALUES (?, ?)', [$key, $value]);
            }
        } catch (\PDOException | \RuntimeException $e) {
            $this->logger->log('warning', 'Could not write the Liddie cache', ['exception' => $e::class]);
        }
    }

    public function delete(string $key): void
    {
        if (preg_match(self::KEY, $key) !== 1) {
            return;
        }
        try {
            $this->db->execute('DELETE FROM liddie_meta WHERE name = ?', [$key]);
        } catch (\PDOException | \RuntimeException $e) {
            $this->logger->log('warning', 'Could not delete from the Liddie cache', ['exception' => $e::class]);
        }
    }
}
