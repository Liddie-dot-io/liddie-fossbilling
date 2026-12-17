<?php

declare(strict_types=1);

/*
 * Syntax check and coding-standard checks for the extension and its tests:
 *
 * - php -l on every PHP file (the bundled liddie-core is generated and checked upstream);
 * - declare(strict_types=1) in every PHP file;
 * - strict comparisons only (no == or !=);
 * - no debugging calls (var_dump, print_r, var_export, dd) in shipped code (the tests use
 *   them on purpose, to prove secrets never reach a dump);
 * - LF line endings, no tabs, no trailing whitespace;
 * - ASCII only in PHP, Twig, JSON and SVG sources (English-only text, no decorative glyphs).
 *
 *   php bin/lint.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$roots = [$root . '/src', $root . '/tests', $root . '/bin'];
$skip = '#/liddie-core/#';
$problems = [];
$checked = 0;

foreach ($roots as $dir) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }
        $path = str_replace('\\', '/', $file->getPathname());
        $relative = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
        if (preg_match($skip, $path) === 1) {
            continue;
        }
        $extension = strtolower($file->getExtension());
        if (!in_array($extension, ['php', 'twig', 'json', 'svg', 'sh', 'css', 'js'], true)) {
            continue;
        }
        $source = (string) file_get_contents($path);
        $checked++;

        if (str_contains($source, "\r")) {
            $problems[] = $relative . ': CRLF line endings';
        }
        foreach (explode("\n", $source) as $number => $line) {
            if (str_contains($line, "\t")) {
                $problems[] = $relative . ':' . ($number + 1) . ': tab character';
            }
            if ($line !== rtrim($line, " \t")) {
                $problems[] = $relative . ':' . ($number + 1) . ': trailing whitespace';
            }
        }
        if (in_array($extension, ['php', 'twig', 'json', 'svg'], true) && preg_match('/[^\x00-\x7F]/', $source) === 1) {
            $problems[] = $relative . ': non-ASCII characters';
        }
        if ($extension !== 'php') {
            continue;
        }

        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        if ($status !== 0) {
            $problems[] = $relative . ': ' . implode(' ', $output);
            continue;
        }

        if (preg_match('/^<\?php\s+(\/\*.*?\*\/\s+)?declare\(strict_types=1\);/s', $source) !== 1) {
            $problems[] = $relative . ': missing declare(strict_types=1)';
        }
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            if ($id === T_IS_EQUAL || $id === T_IS_NOT_EQUAL) {
                $problems[] = $relative . ':' . $line . ': loose comparison ' . $text;
            }
            if ($id === T_STRING && !str_starts_with($relative, 'tests/') && in_array(strtolower($text), ['var_dump', 'print_r', 'var_export', 'dd'], true)) {
                $problems[] = $relative . ':' . $line . ': debugging call ' . $text;
            }
        }
    }
}

foreach ($problems as $problem) {
    fwrite(STDERR, $problem . "\n");
}
echo $checked . ' files checked, ' . count($problems) . " problem(s)\n";
exit($problems === [] ? 0 : 1);
