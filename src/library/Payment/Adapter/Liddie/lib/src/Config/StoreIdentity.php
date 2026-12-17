<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Config;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\StoreId;

/**
 * The per-install store id, generated once and kept in liddie_meta. It is written into
 * every payment's metadata, so a payment of another store on the same Liddie account is
 * never matched to an invoice of this one. Generation is race-safe (INSERT IGNORE, then
 * read back the winner).
 */
final class StoreIdentity
{
    private const NAME = 'store_id';

    public function __construct(private readonly Database $db)
    {
        Schema::ensure($db);
    }

    public function storeId(): string
    {
        $current = $this->read();
        if ($current !== null) {
            return $current;
        }
        $this->db->execute($this->db->insertIgnore() . ' INTO liddie_meta (name, value) VALUES (?, ?)', [self::NAME, StoreId::generate()]);

        return $this->read() ?? throw new \RuntimeException('The Liddie store id could not be stored');
    }

    private function read(): ?string
    {
        $row = $this->db->fetchRow('SELECT value FROM liddie_meta WHERE name = ?', [self::NAME]);
        $value = $row['value'] ?? null;

        return \is_string($value) && StoreId::isValid($value) ? $value : null;
    }
}
