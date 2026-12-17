<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;

/**
 * FOSSBilling names a newly installed payment gateway after its code ("Liddie") and shows
 * that name to the payer as the payment method. The core term table defines the payer-facing
 * title once (Terms::PAYMENT_METHOD_TITLE, "Pay with crypto"), so the module gives every
 * Liddie gateway that still carries FOSSBilling's install name that title, ONCE per gateway:
 * a title the merchant chose is never touched, and a merchant who later renames it back to
 * "Liddie" keeps that name (the gateway is recorded in liddie_meta as titled).
 */
final class DefaultTitle
{
    /** The name FOSSBilling gives the gateway on install (its adapter code). */
    public const INSTALL_NAME = 'Liddie';

    private const MARK = 'default_title:';

    /** The number of gateways that received the default title. Never throws. */
    public static function apply(Database $db): int
    {
        try {
            Schema::ensure($db);
            $rows = $db->fetchAll('SELECT id FROM pay_gateway WHERE gateway = ? AND name = ?', [self::INSTALL_NAME, self::INSTALL_NAME]);
            $titled = 0;
            foreach ($rows as $row) {
                $id = Row::int($row['id'] ?? null);
                if ($id < 1) {
                    continue;
                }
                // Claimed once per gateway: the first request to claim it renames it.
                if ($db->execute($db->insertIgnore() . ' INTO liddie_meta (name, value) VALUES (?, ?)', [self::MARK . $id, '1']) === 0) {
                    continue;
                }
                $titled += $db->execute('UPDATE pay_gateway SET name = ? WHERE id = ? AND gateway = ? AND name = ?', [Terms::PAYMENT_METHOD_TITLE, $id, self::INSTALL_NAME, self::INSTALL_NAME]);
            }

            return $titled;
        } catch (\PDOException | \RuntimeException) {
            return 0;
        }
    }
}
