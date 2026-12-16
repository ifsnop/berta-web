<?php
// One-off: removes the SASSC screenings that berta-web copied into projects before f507297, when a SASSC sensor's
// range was changed. Each copy is removed only if it is byte for byte the SASSC screening, after its .rdb is
// rewritten to name the SASSC screening by its absolute path. Uploaded screenings are never touched.
//
//   php bin/remove-copied-screenings.php [--dry-run] [project…]
//
// With no project, all of them. Running it again does nothing.

declare(strict_types=1);

require dirname(__DIR__) . '/lib/autoload.php';

use BertaWeb\App;

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$names = array_values(array_filter($args, static fn (string $a): bool => '--dry-run' !== $a));

try {
    $app = App::fromConfig();
    $names = $names ?: array_column($app->projects->all(), 'name');
    $removed = 0;
    foreach ($names as $project) {
        foreach ($app->projects->removeCopiedScreenings($project, $dryRun) as $entry) {
            printf("%s/%s: %s (%s)\n", $project, $entry['sensor'], $entry['action'], $entry['detail']);
            $removed += 'kept' === $entry['action'] ? 0 : 1;
        }
    }
    printf("%s%d copied screening(s) %s in %d project(s)\n", $dryRun ? '[dry run] ' : '', $removed,
        $dryRun ? 'to remove' : 'removed', count($names));
} catch (Throwable $e) {
    fwrite(STDERR, 'remove-copied-screenings: ' . $e->getMessage() . "\n");
    exit(1);
}
