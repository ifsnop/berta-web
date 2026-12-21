<?php
// End to end: jobs queued with the queue and run by bin/berta-worker.php (PLAN phase 1 acceptance criteria).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Queue;

const ALL10 = ['alcolea', 'barajas', 'canchoblanco', 'erillas', 'monflorite', 'paracuellos1', 'paracuellos2', 'sesolles',
    'valdespina', 'valladolid'];

function request(array $change = []): array
{
    return array_merge(['project' => 'SASSC', 'sensors' => ['barajas', 'paracuellos1'],
        'steps' => ['min' => 100, 'max' => 140, 'step' => 20], 'mono' => false, 'multi' => true, 'cone' => false,
        'grouping' => 'level'], $change);
}

function longRequest(): array
{
    return request(['sensors' => ALL10, 'steps' => ['min' => 0, 'max' => 400, 'step' => 10], 'mono' => true]);
}

/** @return resource */
function startWorker(string $log, bool $untilEmpty = false)
{
    return startPhp('bin/berta-worker.php', $untilEmpty ? ['--until-empty'] : [], $log);
}

function runUntilEmpty(string $log): void
{
    $worker = startWorker($log, true);
    waitFor(fn () => !proc_get_status($worker)['running'], 120);
    proc_close($worker);
}

// 1. A short multi-radar job, and the order of two jobs.
$app = testApp();
$queue = $app->queue;
$log = $app->paths->data() . '/worker.log';
$a = $queue->enqueue(request());
$b = $queue->enqueue(request(['mono' => true, 'grouping' => 'sensor', 'steps' => ['min' => 100, 'max' => 120, 'step' => 20]]));
runUntilEmpty($log);
$sa = $queue->status($a);
eq(Queue::FINISHED, $sa['state'], 'job -2 finished');
eq([100, 120, 140], $sa['done'], 'progress 3/3');
eq(3, $sa['levels'], 'levels from BERTA-NIVELES');
eq(['MULTI/baras_para1/100.kmz', 'MULTI/baras_para1/120.kmz', 'MULTI/baras_para1/140.kmz'], array_column($sa['kmz'], 'path'),
    'MULTI KMZ, no MONO/');
check(!is_dir($app->paths->job($a) . '/output/MONO'), 'no MONO/ without -1');
$sb = $queue->status($b);
eq(Queue::FINISHED, $sb['state'], 'job -1 -2 finished');
check([] !== array_filter(array_column($sb['kmz'], 'path'), fn ($p) => str_starts_with($p, 'MONO/barajas/')), 'grouping by sensor: MONO/<sensor>/');
check([] === array_filter(array_column($sb['kmz'], 'path'), fn ($p) => str_starts_with($p, 'MONO/100/')), 'and no MONO/<level>/');
preg_match_all('/job (\S+): started/', (string) file_get_contents($log), $m);
eq([$a, $b], $m[1], 'two jobs run in queue order');
eq([], $queue->runningIds(), 'no running markers left');
check(str_contains(strtok((string) file_get_contents($app->paths->job($a) . '/log.txt'), "\n"), " berta-web> 'setsid' "),
    'log.txt starts with the BERTA command');
eq(BertaWeb\Worker::codeVersion(), BertaWeb\Worker::codeVersion(), 'the code version is stable while nothing changes');

// 2. Cancel a long job (10 sensors, 0-400, empty cache) while it runs.
$worker = startWorker($log);
$long = $queue->enqueue(longRequest());
check(waitFor(fn () => null !== ($queue->status($long)['levels'] ?? null), 30), 'long job started');
$t = microtime(true);
$queue->cancel($long);
check(waitFor(fn () => Queue::CANCELLED === $queue->status($long)['state'], 15), 'long job cancelled');
check(microtime(true) - $t < 15, sprintf('cancelled in %.1f s (< 15 s)', microtime(true) - $t));
check(waitFor(fn () => [] === bertaPids($app->paths->job($long)), 5), 'no BERTA processes left after cancel');

// 3. SIGTERM to the worker stops the running job as cancelled ("worker stopped") and ends the worker.
$stopped = $queue->enqueue(request(['sensors' => array_slice(ALL10, 0, 6), 'steps' => ['min' => 5, 'max' => 395, 'step' => 10], 'mono' => true]));
check(waitFor(fn () => null !== ($queue->status($stopped)['levels'] ?? null), 30), 'job started');
proc_terminate($worker, SIGTERM);
check(waitFor(fn () => !proc_get_status($worker)['running'], 20), 'worker ended on SIGTERM');
proc_close($worker);
$s = $queue->status($stopped);
eq(Queue::CANCELLED, $s['state'], 'its job is cancelled');
eq('worker stopped', $s['error'], 'reason: worker stopped');
check([] === bertaPids($app->paths->job($stopped)), 'no BERTA processes left after SIGTERM');

// 4. kill -9 of the worker mid-job: on restart the job is failed ("interrupted") and the queue goes on.
$app2 = testApp(); // fresh cache, so the long job is long again
$queue2 = $app2->queue;
$log2 = $app2->paths->data() . '/worker.log';
$killed = $queue2->enqueue(longRequest());
$next = $queue2->enqueue(request());
$worker = startWorker($log2);
check(waitFor(fn () => null !== ($queue2->status($killed)['levels'] ?? null), 30), 'job started before kill -9');
$workerPid = proc_get_status($worker)['pid'];
posix_kill($workerPid, SIGKILL);
waitFor(fn () => !proc_get_status($worker)['running'], 5);
proc_close($worker);
eq(Queue::RUNNING, $queue2->status($killed)['state'], 'after kill -9 the job still says running');
runUntilEmpty($log2);
$s = $queue2->status($killed);
eq(Queue::FAILED, $s['state'], 'restarted worker marks it failed');
eq('interrupted', $s['error'], 'reason: interrupted');
eq(Queue::FINISHED, $queue2->status($next)['state'], 'the queue went on');
check(waitFor(fn () => [] === bertaPids($app2->paths->job($killed)), 10), 'no BERTA processes left after kill -9');

finish();
