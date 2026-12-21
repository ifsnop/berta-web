<?php
// Coverage filters (BERTA's docs/filters.md, berta-web-filters-plan.md §7): they travel with the sensor, are checked
// by BERTA before they are written, and a job uses a copy of the ones it chose.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Files;
use BertaWeb\InvalidRequest;
use BertaWeb\Queue;

// SASSC data of its own, with filters: paracuellos1 has "sur", its primary a plain one, barajas a malformed one.
$root = sys_get_temp_dir() . '/berta-web-filters-' . bin2hex(random_bytes(4));
register_shutdown_function(static fn () => Files::deleteTree($root));
$rbk = "$root/sassc/radar_data.rbk";
mkdir($rbk, 0775, true);
foreach (glob(Config::root() . '/berta/spain.tsk/radar_data.rbk/*') ?: [] as $file) {
    copy($file, "$rbk/" . basename($file));
}
$sur = "# south\n20, 60, 150, 210, 0, 400\n";
file_put_contents("$rbk/paracuellos1.filter-sur", $sur);
file_put_contents("$rbk/paracuellos1-psr.filter", "0, 300, 100, 140, 0, 400\n");
file_put_contents("$rbk/barajas.filter-mal", "60, 20, 0, 90, 0, 100\n");
$sasscBefore = array_map('sha1_file', glob("$rbk/*"));

$app = testApp(['sassc' => "$root/sassc"]);
$projects = $app->projects;
$queue = $app->queue;
$projects->create('p');
$dir = $app->paths->project('p') . '/sensors';
$filtersOf = fn (string $sensor, string $project = 'p'): array => array_column(
    array_column($app->sensors->forApi($project), null, 'name')[$sensor]['filters'], null, 'name');
$own = fn (): array => array_values(array_diff(scandir($dir) ?: [], ['.', '..']));

// The list: every sensor has its filters, a malformed one with BERTA's message.
$p1 = $filtersOf('paracuellos1', 'SASSC');
eq(['paracuellos1.filter-sur'], array_keys($p1), 'paracuellos1: its filter');
eq(['sur', null, 20], [$p1['paracuellos1.filter-sur']['label'], $p1['paracuellos1.filter-sur']['error'],
    $p1['paracuellos1.filter-sur']['sectors'][0]['rho_ini_nm']], 'label, no error, sectors');
eq('', $filtersOf('paracuellos1-psr', 'SASSC')['paracuellos1-psr.filter']['label'], 'the plain filter: empty label');
eq([true, false], [$p1['paracuellos1.filter-sur']['comments'], $filtersOf('paracuellos1-psr', 'SASSC')['paracuellos1-psr.filter']['comments']],
    'comments: whether the file has any');
check(str_starts_with((string) $filtersOf('barajas', 'SASSC')['barajas.filter-mal']['error'], 'línea 1'), 'malformed: BERTA says why');
eq([], $filtersOf('alcolea', 'SASSC'), 'no filters: []');

// A malformed filter writes nothing and does not copy the sensor.
throws(fn () => $projects->saveFilter('p', 'paracuellos1', 'mal', "1, 2, 3\n", false), InvalidRequest::class, 'malformed: 422', 'línea 1');
throws(fn () => $projects->saveFilter('p', 'paracuellos1', 'a b', $sur, false), InvalidRequest::class, 'label with a space: rejected', 'Invalid filter name');
throws(fn () => $projects->saveFilter('p', 'paracuellos1', '../x', $sur, false), InvalidRequest::class, 'label with a path: rejected');
throws(fn () => $projects->saveFilter('SASSC', 'paracuellos1', 'x', $sur, false), InvalidRequest::class, 'SASSC is read-only', 'read-only');
eq([], $own(), 'nothing written, sensor not copied');

// Adding a filter to a SASSC sensor copies it with all the filters of its .rdb.
$projects->saveFilter('p', 'paracuellos1', 'norte', [[0, 40.5, 330, 30, 100, 200]], false);
eq(['paracuellos1-psr.filter', 'paracuellos1.filter-norte', 'paracuellos1.filter-sur', 'paracuellos1.rdb'], $own(),
    'copied with the filters of paracuellos1 and its primary, and the new one');
eq('sassc-modified', array_column($app->sensors->forApi('p'), null, 'name')['paracuellos1']['origin'], 'the sensor is now the project\'s');
eq("# rho_ini, rho_fin (NM), theta_ini, theta_fin (grados), fl_ini, fl_fin\n0, 40.5, 330, 30, 100, 200\n",
    file_get_contents("$dir/paracuellos1.filter-norte"), 'written from sectors, with a decimal point');
eq($sur, $projects->filterText('p', 'paracuellos1', 'sur'), 'the text of a filter, comments included');
check(!$filtersOf('paracuellos1')['paracuellos1.filter-norte']['comments'], 'written from sectors: its header is not a comment');
eq($sasscBefore, array_map('sha1_file', glob("$rbk/*")), 'SASSC is not touched');
throws(fn () => $projects->saveFilter('p', 'paracuellos1', 'sur', $sur, false), InvalidRequest::class, 'exists: 409', 'already has');
$projects->saveFilter('p', 'paracuellos1', 'sur', "20, 70, 150, 210, 0, 400\n", true);
eq("20, 70, 150, 210, 0, 400\n", file_get_contents("$dir/paracuellos1.filter-sur"), 'replaced');
$projects->saveFilter('p', 'paracuellos1', 'sur2', "20, 70, 150, 210, 0, 400\n", true, 'sur');
check(!is_file("$dir/paracuellos1.filter-sur") && is_file("$dir/paracuellos1.filter-sur2"), 'renamed');

// Changing the range of a SASSC sensor with filters keeps them; deleting one of a SASSC sensor copies it first.
$projects->setRange('p', 'barajas', 90);
check(is_file("$dir/barajas.filter-mal"), 'range changed: the filters came along, malformed too');
$projects->create('q');
$projects->deleteFilter('q', 'paracuellos1-psr', '');
$qdir = $app->paths->project('q') . '/sensors';
eq(['paracuellos1.filter-sur', 'paracuellos1.rdb'], array_values(array_diff(scandir($qdir), ['.', '..'])), 'deleting copies the sensor and the other filters');
throws(fn () => $projects->deleteFilter('q', 'paracuellos1-psr', ''), InvalidRequest::class, 'deleting it again: 404', 'has no filter');

// Renaming a project sensor renames the filters of its .rdb, primary included; deleting it leaves none.
$projects->renameSensor('p', 'paracuellos1', 'para');
eq(['barajas.filter-mal', 'barajas.rdb', 'para-psr.filter', 'para.filter-norte', 'para.filter-sur2', 'para.rdb'], $own(), 'renamed with its filters');
$projects->deleteSensor('p', 'para');
eq(['barajas.filter-mal', 'barajas.rdb'], $own(), 'deleted with its filters');
eq(['paracuellos1.filter-sur'], array_keys($filtersOf('paracuellos1')), 'the SASSC sensor shows again, with its own filters');

// x-psr.rdb next to x.rdb: its filters are its own.
$projects->setRange('p', 'paracuellos1', 100);
copy("$rbk/barajas.rdb", "$dir/paracuellos1-psr.rdb");
file_put_contents("$dir/paracuellos1-psr.filter-solo", "0, 10, 0, 90, 0, 10\n");
$projects->renameSensor('p', 'paracuellos1', 'pa');
check(is_file("$dir/paracuellos1-psr.filter-solo") && is_file("$dir/paracuellos1-psr.rdb"), 'renaming x leaves x-psr.rdb\'s filters');
$projects->reset('p');

// A job's log: the end of a long one, from a whole line.
$logJob = $queue->enqueue(['project' => 'SASSC', 'sensors' => ['barajas'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'mono' => true]);
eq(['log' => '', 'truncated' => false], $queue->log($logJob), 'not started: an empty log');
$line = str_repeat('x', 99) . "\n";
file_put_contents($app->paths->job($logJob) . '/log.txt', "first\n" . str_repeat($line, (int) (Queue::LOG_MAX_BYTES / 100) + 5) . "E> last\n");
$tail = $queue->log($logJob);
check($tail['truncated'] && strlen($tail['log']) <= Queue::LOG_MAX_BYTES && str_starts_with($tail['log'], 'xxx') && str_ends_with($tail['log'], "E> last\n")
    && !str_contains($tail['log'], 'first'), 'a long log: its last MB, from a whole line');
throws(fn () => $queue->log('20000101-000000-000000-dead'), InvalidRequest::class, 'log of an unknown job', 'not found');
$queue->cancel($logJob); // still queued: cancelling removes it

// Jobs.
$request = ['project' => 'SASSC', 'sensors' => ['paracuellos1', 'paracuellos1-psr', 'barajas'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1],
    'mono' => false, 'multi' => true, 'cone' => false];
foreach ([
    'unknown filter' => ['paracuellos1' => 'paracuellos1.filter-norte'],
    'malformed filter' => ['barajas' => 'barajas.filter-mal'],
    'another sensor\'s filter' => ['paracuellos1' => 'paracuellos1-psr.filter'],
    'sensor not chosen' => ['alcolea' => 'alcolea.filter'],
    'a list' => ['paracuellos1.filter-sur'],
] as $what => $filters) {
    throws(fn () => $queue->enqueue($request + ['filters' => $filters]), InvalidRequest::class, "job rejected: $what");
}
$both = ['paracuellos1-psr' => 'paracuellos1-psr.filter', 'paracuellos1' => 'paracuellos1.filter-sur'];
$id = $queue->enqueue($request + ['filters' => $both]);
$job = $queue->job($id);
eq(['paracuellos1' => 'paracuellos1.filter-sur', 'paracuellos1-psr' => 'paracuellos1-psr.filter'], $job['filters'], 'x and x-psr each with a filter, sorted');
$input = $app->paths->job($id) . '/input/radar_data.rbk';
check(is_file("$input/paracuellos1.filter-sur") && !is_link("$input/paracuellos1.filter-sur") && is_file("$input/paracuellos1-psr.filter"),
    'the filters are copied next to the SASSC link');
$args = $app->berta->calculationArgs($job, '/j', '/c');
eq('paracuellos1.filter-sur paracuellos1-psr.filter', $args[array_search('-F', $args, true) + 1], '-F with the names in one argument');
$plain = $queue->enqueue($request);
check(!array_key_exists('filters', $queue->job($plain)), 'no filters: not in job.json');
check(!in_array('-F', $app->berta->calculationArgs($queue->job($plain), '/j', '/c'), true), 'no filters: no -F');
file_put_contents("$rbk/paracuellos1.filter-sur", "0, 5, 0, 10, 0, 10\n");
eq("# south\n20, 60, 150, 210, 0, 400\n", file_get_contents("$input/paracuellos1.filter-sur"), 'a filter changed after queueing does not change the job');

// Not calculated again only if the filters are the same, name and content.
$once = fn (array $filters = []): array => $queue->enqueueOnce($request + ($filters ? ['filters' => $filters] : []));
$a = $once(['paracuellos1' => 'paracuellos1.filter-sur']);
eq([false, true], [$a['reused'], $once(['paracuellos1' => 'paracuellos1.filter-sur'])['reused']], 'same filter: the same job');
eq($plain, $once()['id'], 'without the filter: the job without filters, not the one with it');
file_put_contents("$rbk/paracuellos1.filter-sur", $sur);
check(!$once(['paracuellos1' => 'paracuellos1.filter-sur'])['reused'], 'the same filter with other content: another job');

// The worker runs a job with its filters: -F in the command at the top of the log, and BERTA applying them.
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 120);
proc_close($worker);
eq(Queue::FINISHED, $queue->status($id)['state'], 'the filtered job finished');
$log = (string) file_get_contents($app->paths->job($id) . '/log.txt');
check(str_contains(strtok($log, "\n"), "'-F' 'paracuellos1.filter-sur paracuellos1-psr.filter'"), 'the log shows -F with both filters');
check(str_contains($log, 'paracuellos1.filter-sur') && substr_count($log, 'I> Filtro de') >= 2, "BERTA's log names each filter it applied");
check(!str_contains((string) file_get_contents($app->paths->job($plain) . '/log.txt'), "'-F'"), 'no filters: no -F in the log');

// Saved selections keep each sensor's filter; the ZIP name needs the filters to match.
$selections = $app->selections;
$s = $selections->create('con filtro', ['paracuellos1', 'barajas'], ['paracuellos1' => 'paracuellos1.filter-sur']);
eq(['paracuellos1' => 'paracuellos1.filter-sur'], $selections->get($s['id'])['filters'], 'filters saved');
check(str_contains((string) file_get_contents($app->paths->selections() . "/{$s['id']}.json"), '"filters": {'), 'written as an object');
$old = $selections->create('vieja', ['alcolea']);
$file = $app->paths->selections() . "/{$old['id']}.json";
file_put_contents($file, json_encode(array_diff_key($old, ['filters' => 1])));
eq([], $selections->get($old['id'])['filters'], 'a selection saved before filters has none');
throws(fn () => $selections->create('x', ['barajas'], ['alcolea' => 'alcolea.filter']), InvalidRequest::class, 'filter of a sensor not in it');
throws(fn () => $selections->create('x', ['barajas'], ['barajas' => 'alcolea.filter']), InvalidRequest::class, 'filter of another sensor');
throws(fn () => $selections->create('x', ['barajas'], ['barajas' => 'barajas.filter-a b']), InvalidRequest::class, 'not a filter name');
eq([], $selections->update($s['id'], null, ['barajas'])['filters'], 'a sensor taken out takes its filter');
$selections->update($s['id'], null, ['paracuellos1', 'barajas'], ['paracuellos1' => 'paracuellos1.filter-sur']);
$name = fn (array $sensors, array $filters, ?array $available = []): ?string => $selections->forSensors($sensors, $filters, fn () => $available)['name'] ?? null;
eq('con filtro', $name(['barajas', 'paracuellos1'], ['paracuellos1' => 'paracuellos1.filter-sur']), 'same sensors and filters: named');
eq(null, $name(['barajas', 'paracuellos1'], []), 'without the filter: not named');
eq(null, $name(['barajas', 'paracuellos1'], ['paracuellos1' => 'paracuellos1.filter-sur', 'barajas' => 'barajas.filter-x']), 'another filter: not named');
eq('con filtro', $name(['barajas'], [], ['barajas' => [], 'paracuellos1' => []]), 'the project lacks the selection\'s filter: that sensor counts as lacking');
eq(null, $name(['barajas'], [], ['barajas' => [], 'paracuellos1' => ['paracuellos1.filter-sur']]), 'the project has it: not named');

finish();
