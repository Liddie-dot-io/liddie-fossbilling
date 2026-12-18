<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Store;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\ProcessedEvents;

/**
 * Keys of the merchant notes already written, of signed webhook deliveries already
 * handled (core replay guard, keys "delivery:<sha256>") and of the payments that once
 * showed money received (core marker "liddie:<invoice>:received:<payment>"), in
 * liddie_event (primary key + INSERT IGNORE).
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

    /**
     * Whether the key is recorded, without recording it (the core's marker
     * "liddie:<invoice>:received:<payment>": a read once showed money received). A database
     * failure is thrown (PDOException or RuntimeException from the Database), never read as
     * "not recorded": an unanswered question must never turn an ended payment with money
     * into a clean expiry.
     */
    public function has(string $key): bool
    {
        if ($key === '' || \strlen($key) > 200) {
            throw new \InvalidArgumentException('Event keys are 1-200 characters');
        }

        return $this->db->fetchRow('SELECT event_key FROM liddie_event WHERE event_key = ?', [$key]) !== null;
    }

    public function forget(string $key): void
    {
        $this->db->execute('DELETE FROM liddie_event WHERE event_key = ?', [$key]);
    }

    /**
     * Delete delivery keys older than $maxAgeSeconds. A delivery outside the webhook
     * timestamp window (300 s) is refused before the replay guard, so older keys are dead
     * weight; note keys are never touched.
     *
     * @return int rows deleted
     */
    public function pruneDeliveries(int $maxAgeSeconds = 86400): int
    {
        $cutoff = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->sub(new \DateInterval('PT' . max(600, $maxAgeSeconds) . 'S'));

        return $this->db->execute(
            'DELETE FROM liddie_event WHERE event_key LIKE ? AND created_at < ?',
            ['delivery:%', $cutoff->format('Y-m-d H:i:s')],
        );
    }

    /** @return list<string> */
    public function keysForInvoice(int $invoiceId): array
    {
        $rows = $this->db->fetchAll('SELECT event_key FROM liddie_event WHERE event_key LIKE ? ORDER BY created_at ASC', ['liddie:' . $invoiceId . ':%']);

        return array_map(static fn (array $r): string => Row::str($r['event_key']), $rows);
    }
}
