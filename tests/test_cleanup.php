<?php
// The daily cleanup (PLAN phase 5).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\App;
use BertaWeb\Config;
use BertaWeb\Files;
use BertaWeb\Queue;

$app = testApp(['old_job_days' => 30, 'cache_max_gb' => 1 / 1024]); // a 1 MB cache
$queue = $app->queue;
$now = time();
$day = 86400;
$request = ['sensors' => ['barajas'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'mono' => true, 'multi' => false];

/** Makes a job look ended on a given day. */
$ended = function (string $state, int $when) use ($queue, $request): string {
    $id = $queue->enqueue($request);
    $claimed = $queue->claim();
    $queue->updateStatus($claimed, ['state' => $state, 'finished' => gmdate('Y-m-d\TH:i:s\Z', $when)]);
    $queue->releaseRunning($claimed);
    return $id;
};
$old = [$ended(Queue::FINISHED, $now - 31 * $day), $ended(Queue::FAILED, $now - 40 * $day), $ended(Queue::CANCELLED, $now - 90 * $day)];
$recent = $ended(Queue::FINISHED, $now - 29 * $day);
$queued = $queue->enqueue($request);
// Queued long ago but still waiting: never deleted.
$job = Files::readJson($app->paths->job($queued) . '/job.json');
$job['created'] = gmdate('Y-m-d\TH:i:s\Z', $now - 100 * $day);
Files::writeJson($app->paths->job($queued) . '/job.json', $job);

// Cache: 1.5 MB in files used at different times.
$cache = $app->paths->cache();
$files = [];
foreach (['a' => 10, 'b' => 5, 'c' => 1, 'd' => 0] as $name => $daysAgo) {
    @mkdir("$cache/$name", 0775, true);
    $path = "$cache/$name/$name-FL100-0000.json";
    file_put_contents($path, str_repeat('x', 400 * 1024));
    touch($path, $now - $daysAgo * $day, $now - $daysAgo * $day);
    $files[$name] = $path;
}
touch($files['a'], $now - 10 * $day, $now - 0 * $day); // modified 10 days ago but read today: recently used

// Leftovers.
file_put_contents($app->paths->tmp() . '/old.zip', 'x');
touch($app->paths->tmp() . '/old.zip', $now - 2 * $day);
mkdir($app->paths->tmp() . '/upload-old');
file_put_contents($app->paths->tmp() . '/upload-old/x.scr', 'x');
touch($app->paths->tmp() . '/upload-old', $now - 2 * $day);
file_put_contents($app->paths->tmp() . '/new.zip', 'x');
mkdir($app->paths->jobs() . '/.tmp-20200101-000000-000000-abcd');
touch($app->paths->jobs() . '/.tmp-20200101-000000-000000-abcd', $now - 3 * $day);

// Dry run: reports, deletes nothing.
$dry = $app->cleanup->run($now, true);
eq(array_values(array_sort($old)), $dry['old_jobs'], 'dry run: the old ended jobs are reported');
check(is_dir($app->paths->job($old[0])) && is_file($files['b']) && is_file($app->paths->tmp() . '/old.zip'), 'dry run deletes nothing');

$report = $app->cleanup->run($now);
eq(array_values(array_sort($old)), $report['old_jobs'], 'old finished, failed and cancelled jobs reported');
foreach (array_merge($old, [$recent, $queued]) as $id) {
    check(is_dir($app->paths->job($id)) && null !== $queue->status($id), "job $id kept: the cleanup never deletes a job");
}
check(!in_array($recent, $report['old_jobs'], true), 'job ended 29 days ago is not old');
check(!in_array($queued, $report['old_jobs'], true), 'queued job is not old, however long it waits');

// 1.6 MB over a 1 MB limit, target 0.9 MB: b (5 days) then c (1 day) go; a was read today, d is new.
eq(2, $report['cache_files'], 'two cache files deleted');
check(!file_exists($files['b']) && !file_exists($files['c']), 'least recently used deleted');
check(is_file($files['a']) && is_file($files['d']), 'recently used kept (access time counts)');
check(!is_dir("$cache/b") && !is_dir("$cache/c"), 'empty cache folders removed');
eq(800 * 1024, $report['cache_bytes'], 'cache now under the target');

eq(['jobs/.tmp-20200101-000000-000000-abcd', 'tmp/old.zip', 'tmp/upload-old'], $report['tmp'], 'old leftovers removed');
check(is_file($app->paths->tmp() . '/new.zip'), 'a recent temporary file is kept');

// Nothing more to do the second time.
$again = $app->cleanup->run($now);
check(0 === $again['cache_files'] && [] === $again['tmp'], 'second run: nothing to delete');
eq($report['old_jobs'], $again['old_jobs'], 'the old jobs are still reported');

// old_job_days 0 and cache_max_gb 0 turn each part off.
$off = new App(Config::fromArray(['data' => $app->paths->data(), 'old_job_days' => 0, 'cache_max_gb' => 0]));
$report = $off->cleanup->run($now + 1000 * $day);
check([] === $report['old_jobs'] && 0 === $report['cache_files'], 'old_job_days 0 and cache 0: nothing reported or deleted');

// The script (BERTA_WEB_CONFIG points to this test's data).
touch($app->paths->tmp() . '/new.zip', $now - 2 * $day);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Config::root() . '/bin/berta-web-cleanup.php') . ' --dry-run 2>&1', $out, $code);
check(0 === $code && str_contains(implode("\n", $out), '[dry run] would delete 1 temporary leftover(s): tmp/new.zip'), 'script --dry-run reports');
check(str_contains(implode("\n", $out), '3 ended job(s) older than 30 days, kept'), 'script reports the old jobs as kept');
check(is_file($app->paths->tmp() . '/new.zip'), 'script --dry-run deletes nothing');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Config::root() . '/bin/berta-web-cleanup.php') . ' 2>&1', $out, $code);
check(0 === $code && !file_exists($app->paths->tmp() . '/new.zip'), 'script deletes the leftover');
foreach ($old as $id) {
    check(is_dir($app->paths->job($id)), "script keeps job $id");
}

finish();

function array_sort(array $a): array
{
    sort($a);
    return $a;
}
