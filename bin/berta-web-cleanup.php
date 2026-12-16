<?php
// Daily cleanup: BERTA's cache above cache_max_gb (least recently used files first) and temporary leftovers older
// than a day. Run by systemd/berta-web-cleanup.timer. It never deletes jobs or projects: it only reports the jobs
// that ended more than old_job_days ago, which a person deletes from the interface after confirming.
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
printf("%d ended job(s) older than %d days, kept: they are deleted from the interface, after confirming%s\n",
    count($report['old_jobs']), $app->config->int('old_job_days'), $report['old_jobs'] ? ': ' . implode(' ', $report['old_jobs']) : '');
printf("%s%s %d cache file(s), %s; cache now %s (limit %s GB)\n", $dryRun ? '[dry run] ' : '', $verb,
    $report['cache_files'], $mb($report['cache_bytes_freed']), $mb($report['cache_bytes']), $app->config->float('cache_max_gb'));
printf("%s%s %d temporary leftover(s)%s\n", $dryRun ? '[dry run] ' : '', $verb, count($report['tmp']),
    $report['tmp'] ? ': ' . implode(' ', $report['tmp']) : '');
