<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * FB-V2-05: the bundled core manifest (liddie-core/manifest.json: core and SDK versions,
 * file hashes) was downloadable over HTTP. The adapter folder answers HTTP only for its
 * images; everything else (PHP sources, the manifest, docs, licenses) is refused by Apache.
 */
final class WebAccessTest extends TestCase
{
    private const ADAPTER = __DIR__ . '/../../src/library/Payment/Adapter/Liddie';

    public function testTheAdapterFolderDeniesEverythingButItsImages(): void
    {
        $file = self::ADAPTER . '/.htaccess';
        self::assertFileExists($file);
        $rules = (string) file_get_contents($file);

        self::assertMatchesRegularExpression('/^\s*Require all denied\s*$/m', $rules);
        self::assertMatchesRegularExpression('/<FilesMatch "\\\\\.svg\$">\s*Require all granted\s*<\/FilesMatch>/', $rules);
        self::assertSame(1, substr_count($rules, 'Require all granted'), 'Only the images are granted');
        self::assertStringNotContainsString('liddie-core/', $rules, 'The rule lives outside the generated bundle, so a rebuild cannot drop it');
    }

    public function testEveryFileThePaymentPageLoadsIsAnImage(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ADAPTER . '/assets', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            self::assertSame('svg', $file->getExtension(), $file->getPathname());
        }
        self::assertDirectoryExists(self::ADAPTER . '/liddie-core/assets/coins');
    }
}
