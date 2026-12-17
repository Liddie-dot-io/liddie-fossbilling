<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\LiddieGateway;
use PHPUnit\Framework\TestCase;

/**
 * One version everywhere it is shown: the code (admin page, user agent), the module
 * manifest (FOSSBilling's extension list, the zip name) and the changelog.
 */
final class VersionTest extends TestCase
{
    public function testTheManifestAndTheChangelogCarryTheCodeVersion(): void
    {
        $root = \dirname(__DIR__, 2);
        $manifest = json_decode((string) file_get_contents($root . '/src/modules/Liddie/manifest.json'), true, 8, JSON_THROW_ON_ERROR);

        self::assertIsArray($manifest);
        self::assertSame(LiddieGateway::VERSION, $manifest['version'] ?? null);
        self::assertStringContainsString('## [' . LiddieGateway::VERSION . '] - ', (string) file_get_contents($root . '/CHANGELOG.md'));
        self::assertStringContainsString('| Latest version | ' . LiddieGateway::VERSION . ' |', (string) file_get_contents($root . '/docs/extension-directory.md'));
    }

    /**
     * FB-V2-04: FOSSBilling records a module's version only when it is activated, so after
     * the files were upgraded the Extensions list kept showing 0.1.1. The module records the
     * version of the files it runs (cron run and Liddie page), on its own row only.
     */
    public function testTheRecordedExtensionVersionFollowsTheInstalledFiles(): void
    {
        $db = new \LiddieFOSSBilling\Db\PdoDatabase(new \PDO('sqlite::memory:'));
        $db->execute('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT, version TEXT)');
        $db->execute("INSERT INTO extension (type, name, status, version) VALUES ('mod', 'liddie', 'installed', '0.1.1'), ('mod', 'other', 'installed', '0.1.1'), ('theme', 'liddie', 'installed', '0.1.1')");

        self::assertTrue(\LiddieFOSSBilling\Admin\InstalledVersion::record($db));
        self::assertFalse(\LiddieFOSSBilling\Admin\InstalledVersion::record($db), 'Nothing to do the second time');

        $versions = [];
        foreach ($db->fetchAll('SELECT type, name, version FROM extension ORDER BY id') as $row) {
            $versions[] = \LiddieFOSSBilling\Db\Row::str($row['type'] ?? null) . '/' . \LiddieFOSSBilling\Db\Row::str($row['name'] ?? null) . ' ' . \LiddieFOSSBilling\Db\Row::str($row['version'] ?? null);
        }
        self::assertSame(['mod/liddie ' . LiddieGateway::VERSION, 'mod/other 0.1.1', 'theme/liddie 0.1.1'], $versions);

        $inactive = new \LiddieFOSSBilling\Db\PdoDatabase(new \PDO('sqlite::memory:'));
        self::assertFalse(\LiddieFOSSBilling\Admin\InstalledVersion::record($inactive), 'No extension table: nothing happens, nothing throws');
    }
}
