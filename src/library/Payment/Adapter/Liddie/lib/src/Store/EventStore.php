<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Store;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\ProcessedEvents;

/**
 * Keys of the merchant notes already written, in liddie_event (primary key + INSERT IGNORE).
 */
final class EventStore implements ProcessedEvents
{
    public function __construct(private readonly Database $db, private readonly Clock $clock)
    {
        Schema::ensure($db);
    }

    public function remember(string $key): bool
    {
        if ($key === '' || \strlen($key) > 200) {
            throw new \InvalidArgumentException('Event keys are 1-200 characters');
        }

        return $this->db->execute(
            $this->db->insertIgnore() . ' INTO liddie_event (event_key, created_at) VALUES (?, ?)',
            [$key, $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        ) === 1;
    }

    public function forget(string $key): void
    {
        $this->db->execute('DELETE FROM liddie_event WHERE event_key = ?', [$key]);
    }

    /** @return list<string> */
    public function keysForInvoice(int $invoiceId): array
    {
        $rows = $this->db->fetchAll('SELECT event_key FROM liddie_event WHERE event_key LIKE ? ORDER BY created_at ASC', ['liddie:' . $invoiceId . ':%']);

        return array_map(static fn (array $r): string => Row::str($r['event_key']), $rows);
    }
}
