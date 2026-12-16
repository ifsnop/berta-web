<?php
// Projects and project sensors (PLAN phase 3 acceptance criteria).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Files;
use BertaWeb\InvalidRequest;
use BertaWeb\Queue;
use BertaWeb\Rdb;

$app = testApp();
$projects = $app->projects;
$sensors = $app->sensors;
$sassc = Config::root() . '/berta/spain.tsk/radar_data.rbk';

/** sha1 and mtime of every file under the SASSC sample, to prove nothing there changes. */
function fingerprint(string $dir): array
{
    $out = [];
    foreach (glob("$dir/*") as $f) {
        $out[basename($f)] = sha1_file($f) . '@' . filemtime($f);
    }
    return $out;
}
$before = fingerprint($sassc);

// Rdb helper.
$rdb = "a: \"1\"\nsecondaryMaximumRange: \"250\"\nprimaryMaximumRange: \"100\"\nz: \"x\"\n";
eq("a: \"1\"\nsecondaryMaximumRange: \"62.5\"\nprimaryMaximumRange: \"100\"\nz: \"x\"\n", Rdb::set($rdb, Rdb::SECONDARY_RANGE, '62.5'),
    'Rdb::set changes only that line');
eq('100', Rdb::get($rdb, Rdb::PRIMARY_RANGE), 'Rdb::get');
eq('62.5', Rdb::formatRange(62.5), 'formatRange decimal');
eq('120', Rdb::formatRange(120.0), 'formatRange integer');

// Create, list, rename, describe, delete.
$created = $projects->create('pruebas', 'Una prueba');
eq('pruebas', $created['name'], 'project created');
throws(fn () => $projects->create('pruebas'), InvalidRequest::class, 'duplicate name: 409', 'already exists');
throws(fn () => $projects->create('sassc'), InvalidRequest::class, "'sassc' is reserved", 'reserved');
throws(fn () => $projects->create('SASSC'), InvalidRequest::class, "'SASSC' is not a valid name");
throws(fn () => $projects->create('../x'), InvalidRequest::class, 'invalid name rejected');
$projects->create('otro');
eq(['otro', 'pruebas'], array_column($projects->all(), 'name'), 'projects listed by name');
$projects->update('otro', 'renombrado', 'nueva descripción');
eq(['pruebas', 'renombrado'], array_column($projects->all(), 'name'), 'project renamed');
eq('nueva descripción', $projects->meta('renombrado')['description'], 'description changed');
throws(fn () => $projects->update('renombrado', 'pruebas', null), InvalidRequest::class, 'rename onto an existing project', 'already exists');
$projects->delete('renombrado');
eq(['pruebas'], array_column($projects->all(), 'name'), 'project deleted');
throws(fn () => $projects->setRange('SASSC', 'barajas', 100), InvalidRequest::class, 'SASSC is read-only', 'read-only');
throws(fn () => $projects->delete('SASSC'), InvalidRequest::class, 'SASSC cannot be deleted', 'read-only');

// A new project lists exactly the SASSC sensors.
eq(array_keys($sensors->sassc()), array_keys($sensors->forProject('pruebas')), 'new project = SASSC sensors');

// Change the range of a SASSC sensor: copied into the project, only the range line changes, SASSC untouched.
$job = ['project' => 'pruebas', 'sensors' => ['barajas', 'paracuellos1'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1],
    'mono' => true, 'multi' => true, 'cone' => false, 'grouping' => 'sensor'];
$sasscRange = $sensors->sassc()['barajas']['alcance_nm'];
$jobBefore = $app->queue->enqueue($job); // queued before the change: must calculate with the SASSC range
$projects->setRange('pruebas', 'barajas', 60);
$dir = $app->paths->project('pruebas') . '/sensors';
check(is_file("$dir/barajas.rdb"), 'SASSC .rdb copied into the project');
eq([], glob("$dir/*.scr"), 'its screening is not copied: screenings are not the user\'s to change');
$original = file("$sassc/barajas.rdb");
$copy = file("$dir/barajas.rdb");
$changed = array_keys(array_diff_assoc($original, $copy));
eq(2, count($changed), 'two lines changed (range and screening)');
eq("secondaryMaximumRange: \"60\"\n", $copy[array_values(array_filter($changed, fn ($i) => str_contains($copy[$i], 'Range')))[0]],
    'secondary range set');
eq(realpath("$sassc/barajas.scr"), Rdb::get(implode('', $copy), Rdb::SCREENING), 'screening line: the SASSC screening, absolute');
eq(realpath("$sassc/barajas.scr"), realpath((string) $sensors->forProject('pruebas')['barajas']['screening']), 'BERTA resolves it to the SASSC file');
$s = $sensors->forProject('pruebas');
eq(60, $s['barajas']['alcance_nm'], 'effective range 60');
eq('sassc-modified', $s['barajas']['origin'], 'origin sassc-modified');
eq('barajas', $s['barajas']['hides'], 'hides the SASSC sensor');
eq($sasscRange, $s['barajas']['original_range_nm'], 'original range kept');
eq($sasscRange, $sensors->sassc()['barajas']['alcance_nm'], 'SASSC range unchanged');

// Project sensor: the range is rewritten in place (new file renamed over).
$projects->setRange('pruebas', 'barajas', 62.5);
eq(62.5, $sensors->forProject('pruebas')['barajas']['alcance_nm'], 'project sensor range rewritten');

// x-psr: the primary range of x.rdb; the copy brings both x and x-psr into the project.
$projects->setRange('pruebas', 'paracuellos1-psr', 80);
$s = $sensors->forProject('pruebas');
eq(80, $s['paracuellos1-psr']['alcance_nm'], 'primary range changed');
eq($sensors->sassc()['paracuellos1']['alcance_nm'], $s['paracuellos1']['alcance_nm'], 'secondary range unchanged');
eq('sassc-modified', $s['paracuellos1']['origin'], 'x comes from the project copy too');
eq('primaryMaximumRange: "80"', trim((string) preg_grep('/^primaryMaximumRange/', file("$dir/paracuellos1.rdb"))[array_key_first(preg_grep('/^primaryMaximumRange/', file("$dir/paracuellos1.rdb")))]),
    'primaryMaximumRange line');
throws(fn () => $projects->setRange('pruebas', 'barajas', 0), InvalidRequest::class, 'range 0 rejected');
throws(fn () => $projects->setRange('pruebas', 'barajas', 501), InvalidRequest::class, 'range 501 rejected');

// Calculations: the job queued before the change used the SASSC range, a new one uses 62.5 NM (another area).
$jobAfter = $app->queue->enqueue($job);
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 60);
proc_close($worker);
eq(Queue::FINISHED, $app->queue->status($jobBefore)['state'], 'job before the change finished');
eq(Queue::FINISHED, $app->queue->status($jobAfter)['state'], 'job after the change finished');
$kmz = fn (string $id) => $app->paths->job($id) . '/output/MONO/barajas/barajas-FL100.kmz';
check(is_file($kmz($jobBefore)) && is_file($kmz($jobAfter)), 'both have the barajas KMZ');
check(sha1_file($kmz($jobBefore)) !== sha1_file($kmz($jobAfter)), 'the new range gives another coverage');
eq(file_get_contents("$sassc/barajas.rdb"), file_get_contents($app->paths->job($jobBefore) . '/input/radar_data.rbk/barajas.rdb'),
    'the earlier job kept the SASSC sensor');
check(!is_link($app->paths->job($jobAfter) . '/input/radar_data.rbk/barajas.rdb'), 'the later job has a copy of the project .rdb');
eq([], glob($app->paths->job($jobAfter) . '/input/radar_data.rbk/*.scr'), 'and no copy of the SASSC screening');

// Rename: x.rdb with a primary renames x and x-psr; the SASSC sensors show again.
$projects->renameSensor('pruebas', 'paracuellos1-psr', 'para-nuevo');
$s = $sensors->forProject('pruebas');
check(isset($s['para-nuevo'], $s['para-nuevo-psr']), 'renamed: x and x-psr');
eq('sassc', $s['paracuellos1']['origin'] ?? null, 'SASSC paracuellos1 shows again');
eq(realpath("$sassc/paracuellos1_EGM96_k.scr") ?: Rdb::get((string) file_get_contents("$sassc/paracuellos1.rdb"), Rdb::SCREENING),
    Rdb::get((string) file_get_contents("$dir/para-nuevo.rdb"), Rdb::SCREENING), 'renamed copy still uses the SASSC screening');
eq([], glob("$dir/*.scr"), 'renaming creates no screening');
check(!file_exists("$dir/paracuellos1.rdb") && !file_exists("$dir/paracuellos1.scr"), 'old files gone');
throws(fn () => $projects->renameSensor('pruebas', 'para-nuevo', 'barajas'), InvalidRequest::class, 'rename onto an existing sensor', 'already has');
throws(fn () => $projects->renameSensor('pruebas', 'alcolea', 'x'), InvalidRequest::class, 'SASSC sensor cannot be renamed', 'SASSC');
$projects->renameSensor('pruebas', 'para-nuevo', 'barajas-psr');
$s = $sensors->forProject('pruebas');
check(isset($s['barajas-psr']), 'a sensor may be called ...-psr');
// The project's barajas.rdb (range changed above) has a primary, barajas-psr, too: barajas-psr.rdb wins.
eq('barajas-psr', $s['barajas-psr']['base'], 'barajas-psr comes from barajas-psr.rdb, not the primary of barajas.rdb');
eq('barajas', $s['barajas']['base'], 'the secondary barajas stays');
eq('sassc-modified', $s['barajas']['origin'], 'barajas still the project copy');
$psrJob = $app->queue->enqueue(['project' => 'pruebas', 'sensors' => ['barajas', 'barajas-psr'],
    'steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'mono' => true, 'multi' => false, 'grouping' => 'sensor']);
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 60);
proc_close($worker);
eq(Queue::FINISHED, $app->queue->status($psrJob)['state'], 'barajas with the project barajas-psr: finished');
check(is_file($app->paths->job($psrJob) . '/output/MONO/barajas-psr/barajas-psr-FL100.kmz'), 'barajas-psr calculated');
check(str_contains((string) file_get_contents($app->paths->job($psrJob) . '/log.txt'), 'N>'), "BERTA's N> warning on the duplicate name");

// A project .rdb hides every sensor of the SASSC .rdb with the same name (no primary in the copy → no x-psr).
copy("$dir/barajas.rdb", "$dir/paracuellos2.rdb"); // its screening line is SASSC's barajas screening
$s = $sensors->forProject('pruebas');
check(isset($s['paracuellos2']) && !isset($s['paracuellos2-psr']), "project x.rdb without primary hides SASSC's x-psr");
unlink("$dir/paracuellos2.rdb");

// Delete a project sensor: the SASSC one comes back.
$projects->deleteSensor('pruebas', 'barajas');
eq('sassc', $sensors->forProject('pruebas')['barajas']['origin'], 'deleted: SASSC barajas back');
throws(fn () => $projects->deleteSensor('pruebas', 'alcolea'), InvalidRequest::class, 'SASSC sensor cannot be deleted', 'SASSC');

// An uploaded screening is the project's own: renamed and deleted with its .rdb. SASSC screenings never are.
$up = $projects->uploadScreening('pruebas', "$sassc/sesolles_EGM96_k.scr", 'sesolles.scr', false);
eq(['exp_le_sesolles.scr'], array_map('basename', glob("$dir/*.scr")), 'upload: its screening in the project');
$projects->renameSensor('pruebas', $up['name'], 'sesolles');
eq(['sesolles.scr'], array_map('basename', glob("$dir/*.scr")), 'rename of an uploaded sensor renames its screening');
eq('sesolles.scr', Rdb::get((string) file_get_contents("$dir/sesolles.rdb"), Rdb::SCREENING), 'and its screening line');
$projects->deleteSensor('pruebas', 'sesolles');
eq([], glob("$dir/*.scr"), 'delete of an uploaded sensor deletes its screening');
$projects->setRange('pruebas', 'erillas', 60);
$projects->deleteSensor('pruebas', 'erillas');
check(is_file("$sassc/erillas.scr") || is_file((string) $sensors->sassc()['erillas']['screening']), 'deleting a modified SASSC sensor leaves the SASSC screening');

// Reset: back to SASSC.
$projects->setRange('pruebas', 'erillas', 50);
$projects->reset('pruebas');
eq(array_keys($sensors->sassc()), array_keys($sensors->forProject('pruebas')), 'reset: same as SASSC');
eq([], array_values(array_diff(scandir($dir), ['.', '..'])), 'reset: no sensor files');

// A job queued before the project is deleted still runs.
$projects->setRange('pruebas', 'erillas', 50);
$late = $app->queue->enqueue(['project' => 'pruebas', 'sensors' => ['erillas'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1],
    'mono' => true, 'multi' => false]);
$projects->delete('pruebas');
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 60);
proc_close($worker);
eq(Queue::FINISHED, $app->queue->status($late)['state'], 'job of a deleted project still finished');

eq($before, fingerprint($sassc), 'nothing under the SASSC directory changed');
eq([], array_filter(scandir($sassc), fn ($f) => str_contains($f, '.tmp-')), 'no temporary files in SASSC');

finish();
