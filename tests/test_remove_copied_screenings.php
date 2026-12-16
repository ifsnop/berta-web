<?php
// bin/remove-copied-screenings.php: projects made before f507297 had SASSC screenings copied next to their .rdb.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Queue;
use BertaWeb\Rdb;

$app = testApp();
$projects = $app->projects;
$sassc = Config::root() . '/berta/spain.tsk/radar_data.rbk';
$sasscBefore = array_map('sha1_file', glob("$sassc/*"));

/** What a range change did before f507297: the .scr copied, the screening line naming the copy. */
$oldStyle = function (string $project, string $sensor, float $range, bool $alterCopy = false) use ($app, $projects): void {
    $projects->setRange($project, $sensor, $range);
    $dir = $app->paths->project($project) . '/sensors';
    $s = $app->sensors->forProject($project)[$sensor];
    $base = $s['base'];
    copy((string) $s['screening'], "$dir/$base.scr");
    if ($alterCopy) {
        file_put_contents("$dir/$base.scr", "\n", FILE_APPEND);
    }
    file_put_contents("$dir/$base.rdb", Rdb::set((string) file_get_contents("$dir/$base.rdb"), Rdb::SCREENING, "$base.scr"));
};

$projects->create('viejo');
$oldStyle('viejo', 'barajas', 60);
$oldStyle('viejo', 'paracuellos1-psr', 80);          // an .rdb with a primary: one .scr for x and x-psr
$oldStyle('viejo', 'erillas', 50, true);             // a copy that no longer matches SASSC
$projects->uploadScreening('viejo', "$sassc/sesolles_EGM96_k.scr", 'sesolles.scr', false);
$dir = $app->paths->project('viejo') . '/sensors';
$scr = fn (): array => array_map('basename', glob("$dir/*.scr"));
eq(['barajas.scr', 'erillas.scr', 'exp_le_sesolles.scr', 'paracuellos1.scr'], $scr(), 'old layout: copies beside the .rdb');
$queued = $app->queue->enqueue(['project' => 'viejo', 'sensors' => ['barajas'], 'steps' => ['min' => 100, 'max' => 100, 'step' => 1],
    'mono' => true, 'multi' => false]); // queued before: keeps its hard-linked copy

$run = function (array $args) use (&$out): int {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Config::root() . '/bin/remove-copied-screenings.php') . ' '
        . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
    return $code;
};

eq(0, $run(['--dry-run']), 'dry run: exit 0');
check(in_array('[dry run] 2 copied screening(s) to remove in 1 project(s)', $out, true), 'dry run reports two');
eq(['barajas.scr', 'erillas.scr', 'exp_le_sesolles.scr', 'paracuellos1.scr'], $scr(), 'dry run removes nothing');

eq(0, $run([]), 'run: exit 0');
$text = implode("\n", $out);
check(str_contains($text, 'viejo/barajas: removed') && str_contains($text, 'viejo/paracuellos1: removed'), 'identical copies removed');
check(str_contains($text, 'viejo/erillas: kept (differs from the SASSC screening'), 'a copy that differs is kept');
check(str_contains($text, "viejo/exp_le_sesolles: kept (uploaded screening: the project's own)"), 'uploaded screening kept');
eq(['erillas.scr', 'exp_le_sesolles.scr'], $scr(), 'only the identical copies are gone');
foreach (['barajas', 'paracuellos1'] as $base) {
    $line = Rdb::get((string) file_get_contents("$dir/$base.rdb"), Rdb::SCREENING);
    check(str_starts_with((string) $line, '/') && is_file((string) $line) && realpath(dirname((string) $line)) === realpath($sassc),
        "$base.rdb now names the SASSC screening");
}
$s = $app->sensors->forProject('viejo');
check($s['barajas']['screening_existe'] && $s['paracuellos1-psr']['screening_existe'] && $s['erillas']['screening_existe'], 'every sensor still has its screening');
eq(60, $s['barajas']['alcance_nm'], 'the range change stays');

eq(0, $run([]), 'second run: exit 0');
check(in_array('0 copied screening(s) removed in 1 project(s)', $out, true), 'second run: nothing to do');

$after = $app->queue->enqueue(['project' => 'viejo', 'sensors' => ['barajas', 'paracuellos1-psr'],
    'steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'mono' => true, 'multi' => false]);
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 60);
proc_close($worker);
eq(Queue::FINISHED, $app->queue->status($queued)['state'], 'job queued before the cleanup finished');
eq(Queue::FINISHED, $app->queue->status($after)['state'], 'job queued after the cleanup finished');
eq($sasscBefore, array_map('sha1_file', glob("$sassc/*")), 'nothing under SASSC changed');

finish();
