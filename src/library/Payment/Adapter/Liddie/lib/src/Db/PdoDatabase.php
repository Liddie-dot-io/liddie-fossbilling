<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Db;

/**
 * Database over a PDO handle (FOSSBilling's shared connection in production).
 */
final class PdoDatabase implements Database
{
    /** @var self::MYSQL|self::SQLITE */
    private readonly string $driver;

    public function __construct(private readonly \PDO $pdo)
    {
        $name = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->driver = match ($name) {
            'mysql' => self::MYSQL,
            'sqlite' => self::SQLITE,
            default => throw new \InvalidArgumentException('Unsupported database driver'),
        };
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function fetchRow(string $sql, array $params = []): ?array
    {
        $rows = $this->fetchAll($sql, $params);

        return $rows[0] ?? null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->run($sql, $params);
        $rows = [];
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $clean = [];
            foreach ($row as $key => $value) {
                $clean[(string) $key] = $value;
            }
            $rows[] = $clean;
        }
        $statement->closeCursor();

        return $rows;
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    public function insertIgnore(): string
    {
        return $this->driver === self::MYSQL ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    }

    public function acquireLock(string $name, int $timeoutSeconds): bool
    {
        if ($this->driver !== self::MYSQL) {
            return true;
        }
        $row = $this->fetchRow('SELECT GET_LOCK(?, ?) AS acquired', [self::lockName($name), max(0, $timeoutSeconds)]);

        return $row !== null && Row::int($row['acquired'] ?? null) === 1;
    }

    public function releaseLock(string $name): void
    {
        if ($this->driver === self::MYSQL) {
            $this->fetchRow('SELECT RELEASE_LOCK(?) AS released', [self::lockName($name)]);
        }
    }

    /** MySQL lock names are limited to 64 characters. */
    private static function lockName(string $name): string
    {
        return 'liddie:' . substr(hash('sha256', $name), 0, 48);
    }

    /** @param list<string|int|null> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new \RuntimeException('The database could not prepare a Liddie statement');
        }
        foreach ($params as $index => $value) {
            $type = match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                $value === null => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            };
            $statement->bindValue($index + 1, $value, $type);
        }
        $statement->execute();

        return $statement;
    }
}
