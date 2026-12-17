<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;

/**
 * Releases up to 0.2.1 stored the payment lifetime in seconds (gateway field `expires_in`).
 * Every Liddie plugin now asks for it in minutes, so the module moves a stored seconds value
 * to the minutes field (`expires_in_minutes`, rounded to the nearest minute, half up) and
 * removes the seconds field, so the settings form shows the lifetime that applies.
 *
 * Until it runs, GatewayConfig reads the seconds field with the same rounding, so a payment
 * never sees a different lifetime before and after the move. A stored value that is not a
 * valid lifetime is left as it is (the gateway keeps reporting it as a problem), and a
 * gateway that already has the minutes field is never touched. The update is conditional on
 * the config it read, so a settings save in between wins. The config holds the keys: it is
 * decoded and encoded here, never logged.
 */
final class LifetimeMinutes
{
    /** The number of gateways whose lifetime was moved to minutes. Never throws. */
    public static function apply(Database $db): int
    {
        try {
            $rows = $db->fetchAll('SELECT id, config FROM pay_gateway WHERE gateway = ?', [DefaultTitle::INSTALL_NAME]);
            $moved = 0;
            foreach ($rows as $row) {
                $id = Row::int($row['id'] ?? null);
                $stored = $row['config'] ?? null;
                if ($id < 1 || !\is_string($stored) || $stored === '') {
                    continue;
                }
                $config = json_decode($stored, true);
                if (!\is_array($config)
                    || \array_key_exists(GatewayConfig::FIELD_EXPIRES_IN_MINUTES, $config)
                    || !\array_key_exists(GatewayConfig::LEGACY_FIELD_EXPIRES_IN, $config)) {
                    continue;
                }
                $minutes = GatewayConfig::legacyMinutes($config[GatewayConfig::LEGACY_FIELD_EXPIRES_IN]);
                if ($minutes === null) {
                    continue;
                }
                unset($config[GatewayConfig::LEGACY_FIELD_EXPIRES_IN]);
                $config[GatewayConfig::FIELD_EXPIRES_IN_MINUTES] = $minutes;
                $moved += $db->execute('UPDATE pay_gateway SET config = ? WHERE id = ? AND gateway = ? AND config = ?', [json_encode($config, JSON_THROW_ON_ERROR), $id, DefaultTitle::INSTALL_NAME, $stored]);
            }

            return $moved;
        } catch (\PDOException | \RuntimeException | \JsonException) {
            return 0;
        }
    }
}
