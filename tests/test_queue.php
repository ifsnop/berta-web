<?php

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Files;
use BertaWeb\InvalidRequest;
use BertaWeb\Queue;

$app = testApp();
$queue = $app->queue;
$paths = $app->paths;
$ok = ['project' => 'SASSC', 'sensors' => ['barajas', 'paracuellos1'], 'steps' => ['min' => 100, 'max' => 140, 'step' => 20],
    'mono' => false, 'multi' => true, 'cone' => false, 'grouping' => 'level'];

// Validation.
$bad = [
    'unknown sensor' => ['sensors' => ['barajas', 'noexiste']],
    'no sensors' => ['sensors' => []],
    'sensor twice' => ['sensors' => ['barajas', 'barajas']],
    'unknown project' => ['project' => 'nope'],
    'invalid project name' => ['project' => '../x'],
    'min > max' => ['steps' => ['min' => 200, 'max' => 100, 'step' => 10]],
    'max > 600' => ['steps' => ['min' => 0, 'max' => 610, 'step' => 10]],
    'step 0' => ['steps' => ['min' => 0, 'max' => 100, 'step' => 0]],
    'step not integer' => ['steps' => ['min' => 0, 'max' => 100, 'step' => '10']],
    'neither -1 nor -2' => ['mono' => false, 'multi' => false],
    'multi with one sensor' => ['sensors' => ['barajas'], 'multi' => true],
    'bad grouping' => ['grouping' => 'radar'],
    'mono not boolean' => ['mono' => 'yes'],
    'no_legend not boolean' => ['no_legend' => 1],
    'level_first not boolean' => ['level_first' => 'yes'],
];
foreach ($bad as $what => $change) {
    throws(fn () => $queue->enqueue(array_merge($ok, $change)), InvalidRequest::class, "rejected: $what");
}
eq([], array_values(array_diff(scandir($paths->jobs()), ['.', '..', 'queue', 'running'])), 'rejected requests leave no files');
eq(['min' => 100, 'max' => 100, 'step' => 1], Queue::parseSteps('100'), 'single level');
eq(['min' => 0, 'max' => 400, 'step' => 10], Queue::parseSteps('0,400,10'), 'steps string');

// Enqueue: job.json, status.json, snapshot and marker.
$id = $queue->enqueue($ok);
$job = $queue->job($id);
eq(['barajas', 'paracuellos1'], $job['sensors'], 'job.json sensors');
eq('level', $job['grouping'], 'job.json grouping');
eq(true, $job['no_legend'], 'no legend unless asked for');
eq(true, $job['level_first'], 'level first unless asked otherwise');
check(in_array('--level-first', $app->berta->calculationArgs($job, '/j', '/c'), true), '--level-first passed to BERTA');
check(!in_array('--level-first', $app->berta->calculationArgs(['level_first' => false] + $job, '/j', '/c'), true), 'off: not passed');
$old = $job;
unset($old['level_first']);
check(!in_array('--level-first', $app->berta->calculationArgs($old, '/j', '/c'), true), 'a job.json from before the option: without it');
$args = $app->berta->calculationArgs(['filters' => ['barajas' => 'barajas.filter'], 'cone' => true, 'mono' => true, 'multi' => true] + $job, '/j', '/c');
$options = array_values(array_filter($args, fn (string $a): bool => 1 === preg_match('/^-/', $a)));
eq($options, array_values(array_unique($options)), 'no option given twice (BERTA rejects it, O10)');
eq(Queue::QUEUED, $queue->status($id)['state'], 'status queued');
check(is_file($paths->queue() . "/$id"), 'queue marker');
$input = $paths->job($id) . '/input/radar_data.rbk';
eq(['barajas.rdb', 'paracuellos1.rdb'], array_values(array_diff(scandir($input), ['.', '..'])), 'one entry per .rdb');
check(is_link("$input/barajas.rdb"), 'SASSC .rdb is a link');
eq(Config::root() . '/berta/spain.tsk/radar_data.rbk/barajas.rdb', readlink("$input/barajas.rdb"), 'link to the SASSC file');

// x and x-psr share one .rdb.
$id2 = $queue->enqueue(array_merge($ok, ['sensors' => ['paracuellos1', 'paracuellos1-psr']]));
eq(['paracuellos1.rdb'], array_values(array_diff(scandir($paths->job($id2) . '/input/radar_data.rbk'), ['.', '..'])), 'x and x-psr: one link');

// Cancel a queued job: marker gone, state cancelled; delete it.
$queue->cancel($id2);
eq(Queue::CANCELLED, $queue->status($id2)['state'], 'queued job cancelled');
check(!is_file($paths->queue() . "/$id2"), 'its marker is gone');
$queue->delete($id2);
check(!is_dir($paths->job($id2)), 'cancelled job deleted');
check(is_file(Config::root() . '/berta/spain.tsk/radar_data.rbk/paracuellos1.rdb'), 'deleting a job keeps the SASSC files');

// Claim, cancel while running, delete rules.
eq($id, $queue->claim(), 'claim takes the oldest');
eq(null, $queue->claim(), 'queue empty');
throws(fn () => $queue->delete($id), InvalidRequest::class, 'a running job cannot be deleted', 'cancel it first');
$queue->cancel($id);
check($queue->isCancelRequested($id), 'running job gets a cancel file');
throws(fn () => $queue->cancel('20261216-000000-000000-0000'), InvalidRequest::class, 'cancel of a missing job');

// FIFO order.
$ids = [];
for ($i = 0; $i < 3; $i++) {
    $ids[] = $queue->enqueue($ok);
}
eq($ids, [$queue->claim(), $queue->claim(), $queue->claim()], 'claimed in queue order');

// Concurrent claims by two processes: every job claimed exactly once.
$markers = [];
for ($i = 0; $i < 60; $i++) {
    $markers[] = $markerId = Files::jobId();
    touch($paths->queue() . "/$markerId");
}
$procs = [];
foreach ([0, 1] as $n) {
    $procs[$n] = proc_open([PHP_BINARY, __DIR__ . '/support/claim_all.php'], [1 => ['pipe', 'w']], $pipes[$n]);
}
$claimed = [];
foreach ([0, 1] as $n) {
    $out = stream_get_contents($pipes[$n][1]);
    proc_close($procs[$n]);
    $claimed[$n] = array_values(array_filter(explode("\n", (string) $out)));
}
$all = array_merge($claimed[0], $claimed[1]);
sort($all);
eq($markers, $all, 'two claimers: every job once');
check(count($claimed[0]) > 0 && count($claimed[1]) > 0, 'both claimers got jobs (' . count($claimed[0]) . '/' . count($claimed[1]) . ')');

// A sensor without a screening cannot be calculated.
$sassc = sys_get_temp_dir() . '/berta-web-sassc-' . bin2hex(random_bytes(4));
mkdir("$sassc/radar_data.rbk", 0777, true);
register_shutdown_function(static fn () => Files::deleteTree($sassc));
copy(Config::root() . '/berta/spain.tsk/radar_data.rbk/barajas.rdb', "$sassc/radar_data.rbk/barajas.rdb");
file_put_contents("$sassc/radar_data.rbk/sinscr.rdb",
    str_replace('./spain.tsk/radar_data.rbk/barajas.scr', '', file_get_contents("$sassc/radar_data.rbk/barajas.rdb")));
symlink(Config::root() . '/berta/spain.tsk/radar_data.rbk/barajas.scr', "$sassc/radar_data.rbk/barajas.scr");
$noScreening = testApp(['sassc' => $sassc]);
throws(fn () => $noScreening->queue->enqueue(array_merge($ok, ['sensors' => ['sinscr'], 'multi' => false, 'mono' => true])),
    InvalidRequest::class, 'sensor without screening rejected', 'no screening');

finish();
