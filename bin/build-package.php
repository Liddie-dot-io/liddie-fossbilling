<?php

declare(strict_types=1);

/*
 * Builds dist/liddie-fossbilling-<version>.zip: the contents of src/ laid out exactly as
 * they go into the FOSSBilling root (library/Payment/Adapter/Liddie and modules/Liddie),
 * plus LICENSE, README.md and CHANGELOG.md inside library/Payment/Adapter/Liddie.
 * Deterministic file order and timestamps.
 *
 *   php bin/build-package.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "The zip extension is required\n");
    exit(2);
}

$root = dirname(__DIR__);
$manifest = json_decode((string) file_get_contents($root . '/src/modules/Liddie/manifest.json'), true, 8, JSON_THROW_ON_ERROR);
$version = is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '';
if (preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
    fwrite(STDERR, "manifest.json has no valid version\n");
    exit(2);
}

$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file instanceof SplFileInfo && $file->isFile()) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src/')));
        $files[$relative] = $file->getPathname();
    }
}
foreach (['LICENSE', 'README.md', 'CHANGELOG.md'] as $doc) {
    // Inside the adapter folder, not a new folder in the FOSSBilling web root.
    $files['library/Payment/Adapter/Liddie/' . $doc] = $root . '/' . $doc;
}
ksort($files, SORT_STRING);

if (!is_dir($root . '/dist') && !mkdir($root . '/dist', 0755, true)) {
    fwrite(STDERR, "Cannot create dist/\n");
    exit(2);
}
$target = $root . '/dist/liddie-fossbilling-' . $version . '.zip';
if (is_file($target)) {
    unlink($target);
}
$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Cannot write $target\n");
    exit(2);
}
$fixed = mktime(0, 0, 0, 1, 1, 2026);
foreach ($files as $name => $path) {
    $zip->addFile($path, $name);
    $zip->setMtimeName($name, $fixed);
}
$zip->close();

echo $target, ' (', count($files), " files, sha256 ", hash_file('sha256', $target), ")\n";
