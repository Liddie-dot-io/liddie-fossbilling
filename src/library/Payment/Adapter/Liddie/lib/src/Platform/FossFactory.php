<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Platform;

use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\PdoDatabase;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Log\FossLogger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\SystemClock;

/**
 * Builds the adapter from FOSSBilling's dependency container.
 */
final class FossFactory
{
    public const GATEWAY_CODE = 'Liddie';

    /**
     * @param \ArrayAccess<string, mixed> $di
     * @param array<array-key, mixed> $config The adapter config FOSSBilling built (stored config + gateway_id + test_mode).
     */
    public static function gateway(\ArrayAccess $di, array $config): LiddieGateway
    {
        $db = self::database($di);
        $logger = $di['logger'];
        if (!\is_object($logger)) {
            throw new \RuntimeException('The FOSSBilling logger is not available');
        }
        $channel = clone $logger;
        if (method_exists($channel, 'setChannel')) {
            $channel->setChannel('liddie');
        }

        return new LiddieGateway(GatewayConfig::fromArray($config), $db, new FossInvoiceBilling($di, $db), new FossLogger($channel), new SystemClock());
    }

    /**
     * The Liddie gateway to use outside a payment request (cron, admin page): the enabled
     * one with the lowest id, else the lowest id. Null when the gateway is not installed.
     *
     * @param \ArrayAccess<string, mixed> $di
     * @return array{id: int, enabled: bool, testMode: bool, title: string, config: array<array-key, mixed>, count: int}|null
     */
    public static function primaryGateway(\ArrayAccess $di): ?array
    {
        $rows = self::database($di)->fetchAll('SELECT id, name, enabled, test_mode, config FROM pay_gateway WHERE gateway = ? ORDER BY enabled DESC, id ASC', [self::GATEWAY_CODE]);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }
        $config = json_decode(\is_string($row['config'] ?? null) ? $row['config'] : '', true);
        $config = \is_array($config) ? $config : [];
        $config['gateway_id'] = (int) $row['id'];
        $config['test_mode'] = (bool) $row['test_mode'];

        return [
            'id' => (int) $row['id'],
            'enabled' => (bool) $row['enabled'],
            'testMode' => (bool) $row['test_mode'],
            'title' => \is_string($row['name'] ?? null) ? $row['name'] : self::GATEWAY_CODE,
            'config' => $config,
            'count' => \count($rows),
        ];
    }

    /**
     * Whether the Liddie module (the scheduled payment check, the admin page) is active. A
     * missing row means it was deactivated or never activated. A failed read counts as
     * active: payments must not stop because of a transient database problem (the checkout
     * itself would fail on the same database anyway).
     *
     * @param \ArrayAccess<string, mixed> $di
     */
    public static function moduleActive(\ArrayAccess $di): bool
    {
        try {
            $row = self::database($di)->fetchRow('SELECT status FROM extension WHERE type = ? AND name = ? LIMIT 1', ['mod', 'liddie']);
        } catch (\PDOException | \RuntimeException) {
            return true;
        }

        return ($row['status'] ?? null) === 'installed';
    }

    /** @param \ArrayAccess<string, mixed> $di */
    public static function database(\ArrayAccess $di): Database
    {
        $dbal = $di['dbal'];
        $pdo = \is_object($dbal) && method_exists($dbal, 'getNativeConnection') ? $dbal->getNativeConnection() : null;
        if (!$pdo instanceof \PDO) {
            throw new \RuntimeException('The FOSSBilling database connection is not available');
        }

        return new PdoDatabase($pdo);
    }
}
