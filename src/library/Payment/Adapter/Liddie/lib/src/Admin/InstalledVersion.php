<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\LiddieGateway;

/**
 * FOSSBilling records a module's version in its `extension` row only when the module is
 * activated, so after the extension files are replaced by a newer release the Extensions
 * list keeps showing the old version. The module records the version of the files it runs
 * after each cron run and when the Liddie admin page opens, on its own row only (type mod,
 * name liddie, installed). Nothing else of the row is touched.
 */
final class InstalledVersion
{
    /** True when the recorded version was changed. Never throws: a failure only means the list shows the old version until the next try. */
    public static function record(Database $db, string $version = LiddieGateway::VERSION): bool
    {
        if (preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
            return false;
        }
        try {
            return $db->execute(
                'UPDATE extension SET version = ? WHERE type = ? AND name = ? AND status = ? AND (version IS NULL OR version <> ?)',
                [$version, 'mod', 'liddie', 'installed', $version],
            ) > 0;
        } catch (\PDOException | \RuntimeException) {
            return false;
        }
    }
}
