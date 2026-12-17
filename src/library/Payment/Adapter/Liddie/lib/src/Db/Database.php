<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Db;

/**
 * The few database operations the adapter needs. Production runs on FOSSBilling's own
 * MySQL/MariaDB connection; unit tests run the same SQL on an in-memory SQLite database.
 * Every value goes through a bound parameter, never into the SQL text.
 */
interface Database
{
    public const MYSQL = 'mysql';
    public const SQLITE = 'sqlite';

    /** @return self::MYSQL|self::SQLITE */
    public function driver(): string;

    /**
     * @param list<string|int|null> $params
     * @return array<string, mixed>|null
     */
    public function fetchRow(string $sql, array $params = []): ?array;

    /**
     * @param list<string|int|null> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * Run a write and return the number of rows it changed (MySQL counts changed rows,
     * not matched rows, which is exactly what a compare-and-set needs).
     *
     * @param list<string|int|null> $params
     */
    public function execute(string $sql, array $params = []): int;

    /** `INSERT IGNORE` on MySQL, `INSERT OR IGNORE` on SQLite. */
    public function insertIgnore(): string;

    /**
     * A named lock held by this connection (MySQL GET_LOCK). It serialises the FOSSBilling
     * side effects of one invoice across concurrent requests. SQLite (tests, one process)
     * always succeeds.
     */
    public function acquireLock(string $name, int $timeoutSeconds): bool;

    public function releaseLock(string $name): void;
}
