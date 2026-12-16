<?php
// Daily cleanup: ended jobs older than retention_days, BERTA's cache above cache_max_gb (least recently used files
// first), and temporary leftovers older than a day. Run by systemd/berta-web-cleanup.timer.
//
//   php bin/berta-web-cleanup.php [--dry-run]
//
// Prints what it removed (or would remove, with --dry-run). Exit code 0, or 1 on an error.

declare(strict_types=1);

require dirname(__DIR__) . '/lib/autoload.php';

use BertaWeb\App;

$options = getopt('h', ['dry-run', 'help']);
if (isset($options['h']) || isset($options['help'])) {
    fwrite(STDOUT, "Usage: php bin/berta-web-cleanup.php [--dry-run]\n");
    exit(0);
}
$dryRun = isset($options['dry-run']);

try {
    $app = App::fromConfig();
    $report = $app->cleanup->run(time(), $dryRun);
} catch (Throwable $e) {
    fwrite(STDERR, 'berta-web-cleanup: ' . $e->getMessage() . "\n");
    exit(1);
}

$verb = $dryRun ? 'would delete' : 'deleted';
$mb = static fn (int $bytes): string => number_format($bytes / 1048576, 1) . ' MB';
printf("%s%s %d job(s) older than %d days%s\n", $dryRun ? '[dry run] ' : '', $verb, count($report['jobs']),
    $app->config->int('retention_days'), $report['jobs'] ? ': ' . implode(' ', $report['jobs']) : '');
printf("%s%s %d cache file(s), %s; cache now %s (limit %s GB)\n", $dryRun ? '[dry run] ' : '', $verb,
    $report['cache_files'], $mb($report['cache_bytes_freed']), $mb($report['cache_bytes']), $app->config->float('cache_max_gb'));
printf("%s%s %d temporary leftover(s)%s\n", $dryRun ? '[dry run] ' : '', $verb, count($report['tmp']),
    $report['tmp'] ? ': ' . implode(' ', $report['tmp']) : '');
