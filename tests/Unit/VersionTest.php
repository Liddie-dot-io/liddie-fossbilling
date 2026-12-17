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
}
