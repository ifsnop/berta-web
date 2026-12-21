<?php
// A calculation that is already done is not repeated while nothing it depends on changes (Queue::enqueueOnce()).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Files;
use BertaWeb\Queue;

// SASSC data and a BERTA of its own, so that both can change here.
$root = sys_get_temp_dir() . '/berta-web-reuse-' . bin2hex(random_bytes(4));
register_shutdown_function(static fn () => Files::deleteTree($root));
mkdir("$root/sassc/radar_data.rbk", 0775, true);
mkdir("$root/berta");
$sample = Config::root() . '/berta/spain.tsk/radar_data.rbk';
foreach (glob("$sample/*") ?: [] as $file) {
    copy($file, "$root/sassc/radar_data.rbk/" . basename($file));
}
foreach ([...glob(Config::root() . '/berta/*.php'), Config::root() . '/berta/composer.lock'] as $file) {
    copy($file, "$root/berta/" . basename($file));
}
symlink(Config::root() . '/berta/vendor', "$root/berta/vendor");

$app = testApp(['sassc' => "$root/sassc", 'berta' => "$root/berta/main.php"]);
$queue = $app->queue;
$request = ['project' => 'SASSC', 'sensors' => ['barajas', 'paracuellos1'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1],
    'mono' => false, 'multi' => true, 'cone' => false, 'grouping' => 'level'];
/** Asks for a calculation: the job it reuses, or null if it queues a new one (which then ends in $state). */
$ask = function (array $change = [], string $state = Queue::FINISHED) use ($queue, $request, &$last): ?string {
    $answer = $queue->enqueueOnce(array_merge($request, $change));
    $last = $answer['id'];
    if ($answer['reused']) {
        return $answer['id'];
    }
    if (Queue::QUEUED !== $state) {
        unlink($GLOBALS['app']->paths->queue() . "/$last");
        $queue->updateStatus($last, ['state' => $state]);
    }
    return null;
};

eq(null, $ask(), 'first time: queued');
$first = $last;
eq($first, $ask(), 'same request: the finished job');
eq($first, $ask(['sensors' => ['paracuellos1', 'barajas']]), 'sensors in another order: the same job');
eq($first, $ask(['grouping' => 'sensor']), 'grouping does not matter without single-radar output');
eq($first, $ask(['steps' => ['min' => 100, 'max' => 100, 'step' => 10]]), 'the step does not matter with a single level');
eq(1, count($queue->all()), 'no job was added');

// What the result depends on.
eq(null, $ask(['steps' => ['min' => 100, 'max' => 120, 'step' => 20]]), 'other levels: queued');
eq(null, $ask(['cone' => true]), 'cone: queued');
eq($first, $ask(['no_legend' => true]), 'no legend is the default: the same job');
eq(null, $ask(['no_legend' => false]), 'with legend: queued');
eq($first, $ask(['level_first' => true]), 'level first is the default: the same job');
eq(null, $ask(['level_first' => false]), 'without level first: queued');
$single = ['sensors' => ['barajas'], 'mono' => true, 'multi' => false];
eq(null, $ask($single), 'single-radar only: queued');
eq($last, $ask($single + ['no_legend' => false]), 'the legend does not matter without multi-radar');
eq(null, $ask($single + ['level_first' => false]), 'level first matters without multi-radar too: queued');
eq(null, $ask(['sensors' => ['barajas', 'paracuellos1', 'paracuellos1-psr']]), 'one more sensor: queued');
eq(null, $ask(['mono' => true]), 'single-radar too: queued');
eq(null, $ask(['mono' => true, 'grouping' => 'sensor']), 'single-radar, another grouping: queued');

// A project: changing a range and changing it back.
$app->projects->create('pruebas');
$inProject = ['project' => 'pruebas'];
$app->projects->setRange('pruebas', 'barajas', 90);
eq(null, $ask($inProject), 'project: queued');
$at90 = $last;
$app->projects->setRange('pruebas', 'barajas', 80);
eq(null, $ask($inProject), 'another range: queued');
$app->projects->setRange('pruebas', 'barajas', 90);
eq($at90, $ask($inProject), 'the first range again: its job');
eq($first, $ask(), 'SASSC is not affected');

// SASSC data: only the content counts.
$rdb = "$root/sassc/radar_data.rbk/barajas.rdb";
touch($rdb, time() + 100);
eq($first, $ask(), '.rdb with another date: the same job');
$screening = (string) $app->sensors->sassc()['barajas']['screening'];
$content = (string) file_get_contents($screening);
file_put_contents($screening, $content . "\n");
eq(null, $ask(), 'screening changed: queued');
file_put_contents($screening, $content);
eq($first, $ask(), 'screening as it was: the first job');

// BERTA.
file_put_contents("$root/berta/main.php", "\n// changed\n", FILE_APPEND);
eq(null, $ask([], Queue::FAILED), 'BERTA changed: queued');

// Only jobs that have the result, or will.
eq(null, $ask([], Queue::CANCELLED), 'the same one failed: queued');
eq(null, $ask([], Queue::QUEUED), 'the same ones failed and cancelled: queued');
$pending = $last;
eq($pending, $ask(), 'the same one is in the queue: that job');
$queue->claim();
$queue->updateStatus($pending, ['state' => Queue::RUNNING]);
eq($pending, $ask(), 'the same one is running: that job');
$queue->cancel($pending);
eq(null, $ask(), 'it is being cancelled: queued');
$queue->delete($last);
eq(null, $ask(), 'the finished job was deleted: queued');

finish();
