<?php
// Runs every tests/test_*.php in its own PHP process, each on a temporary data directory.
// Usage: php tests/run.php [filter]   (filter: part of a test file name, e.g. "queue")

declare(strict_types=1);

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/test_*.php') ?: [];
sort($files);
$failed = [];
$start = microtime(true);
foreach ($files as $file) {
    if ('' !== $filter && !str_contains(basename($file), $filter)) {
        continue;
    }
    $name = basename($file, '.php');
    echo "── $name\n";
    $t = microtime(true);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file), $code);
    printf("   %s (%.1f s)\n", 0 === $code ? 'ok' : "FAILED (exit $code)", microtime(true) - $t);
    if (0 !== $code) {
        $failed[] = $name;
    }
}
printf("\n%s in %.1f s\n", $failed ? 'FAILED: ' . implode(', ', $failed) : 'All tests passed', microtime(true) - $start);
exit($failed ? 1 : 0);
