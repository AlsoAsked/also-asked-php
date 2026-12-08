<?php

declare(strict_types=1);

/*
 * Checks that the Composer dist holds only what the plan allows (section 4.7): composer.json, the licence, the docs
 * and src/. Run on a directory made by `git archive`, so `export-ignore` has already left files out.
 *
 *     php tools/check-dist.php <dir>
 */

const ALLOWED_FILES = ['composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'UPGRADE.md', 'SECURITY.md'];

$dir = $argv[1] ?? null;
if (!\is_string($dir) || !\is_dir($dir)) {
    \fwrite(STDERR, "usage: php tools/check-dist.php <dir>\n");

    exit(2);
}

$problems = [];
$found = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile()) {
        continue;
    }
    $relative = \substr($file->getPathname(), \strlen(\rtrim($dir, '/')) + 1);
    $found[] = $relative;
    if (!\str_starts_with($relative, 'src/') && !\in_array($relative, ALLOWED_FILES, true)) {
        $problems[] = "{$relative} must not ship in the dist";
    }
}
foreach (['composer.json', 'LICENSE', 'README.md'] as $required) {
    if (!\in_array($required, $found, true)) {
        $problems[] = "{$required} is missing from the dist";
    }
}
foreach ($problems as $problem) {
    \fwrite(STDERR, $problem."\n");
}
\fwrite(STDOUT, \count($found).' files in the dist'.($problems === [] ? '' : ', '.\count($problems).' problems')."\n");

exit($problems === [] ? 0 : 1);
