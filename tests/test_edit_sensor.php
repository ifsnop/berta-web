<?php
// Editing a sensor's range, cone of silence, type and usage in a project (Projects::editSensor, api/sensors.php).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\InvalidRequest;
use BertaWeb\Projects;
use BertaWeb\Rdb;

$app = testApp();
$projects = $app->projects;
$projects->create('p');
$dir = $app->paths->project('p') . '/sensors';
$sassc = Config::root() . '/berta/spain.tsk/radar_data.rbk';
$sasscBefore = array_map('sha1_file', glob("$sassc/*"));
$list = fn (): array => array_column($app->sensors->forApi('p'), null, 'name');
$cone = fn (string $sensor): float => (float) $list()[$sensor]['cone_deg']; // whole numbers come as integers

// Rdb::put: changes a line, or adds it.
eq("a: \"2\"\n", Rdb::put("a: \"1\"\n", 'a', '2'), 'put changes the line');
eq("a: \"1\"\nusage: \"civil\"\n", Rdb::put('a: "1"', 'usage', 'civil'), 'put adds a missing line');

// Nothing is written unless every value is right.
foreach ([
    'nothing' => [], 'unknown field' => ['lat' => 1], 'a name with them' => ['range_nm' => 100, 'name' => 'x'],
    'range not a number' => ['range_nm' => '100'], 'range null' => ['range_nm' => null], 'range over 500' => ['range_nm' => 501],
    'cone not a number' => ['cone_deg' => '45'], 'cone null' => ['cone_deg' => null], 'cone negative' => ['cone_deg' => -1],
    'cone over 90' => ['cone_deg' => 90.5], 'unknown type' => ['type' => 'x'], 'type null' => ['type' => null],
    'unknown usage' => ['usage' => "civil\"\nscreening: \"x"], 'one good, one bad' => ['range_nm' => 100, 'cone_deg' => 91],
] as $what => $changes) {
    throws(fn () => $projects->editSensor('p', 'barajas', $changes), InvalidRequest::class, "rejected: $what");
}
eq(['.', '..'], scandir($dir), 'nothing written');
throws(fn () => $projects->editSensor('SASSC', 'barajas', ['cone_deg' => 30]), InvalidRequest::class, 'SASSC is read-only', 'read-only');

// A SASSC sensor is copied, and only those lines (and the screening's) change.
$projects->editSensor('p', 'barajas', ['range_nm' => 120, 'cone_deg' => 30.5, 'type' => 'secondary', 'usage' => 'military']);
$s = $list()['barajas'];
eq([120.0, 30.5, 'secondary', 'secondary', 'military', 'military', 'sassc-modified'],
    [(float) $s['range_nm'], $s['cone_deg'], $s['type'], $s['kind'], $s['usage'], $s['usage_group'], $s['origin']], 'all four changed at once');
$changed = array_diff_assoc(file("$dir/barajas.rdb"), file("$sassc/barajas.rdb"));
eq([], array_values(array_filter($changed, fn (string $l): bool => 1 !== preg_match('/^(screening|secondaryMaximumRange|secondaryConeOfSilence|radarType|usage):/', $l))),
    'no other line changed');
eq($sasscBefore, array_map('sha1_file', glob("$sassc/*")), 'SASSC is not touched');
$projects->editSensor('p', 'barajas', ['cone_deg' => 0]);
eq([0.0, 120.0], [$cone('barajas'), (float) $list()['barajas']['range_nm']], 'cone 0, and the rest stays');

// x and x-psr: a cone each; type and usage shared.
$secondary = $cone('paracuellos1');
$projects->editSensor('p', 'paracuellos1-psr', ['cone_deg' => 20, 'usage' => 'simulated']);
$l = $list();
eq([20.0, $secondary], [$cone('paracuellos1-psr'), $cone('paracuellos1')], 'the primary has its own cone');
eq(['simulated', 'other'], [$l['paracuellos1']['usage'], $l['paracuellos1']['usage_group']], 'the usage is of both');

// Without a primary x-psr goes, its filters stay on disk and come back with it, or follow a rename.
$projects->saveFilter('p', 'paracuellos1-psr', 'sur', [[0, 10, 0, 90, 0, 10]], false);
$projects->editSensor('p', 'paracuellos1', ['type' => 'ModeS']);
$l = $list();
check(!isset($l['paracuellos1-psr']) && 'modes' === $l['paracuellos1']['kind'], 'no primary: x-psr is gone, also SASSC\'s');
$projects->editSensor('p', 'paracuellos1', ['type' => 'primary/secondary']);
$l = $list();
eq(['paracuellos1-psr.filter-sur', 20.0], [$l['paracuellos1-psr']['filters'][0]['name'], $cone('paracuellos1-psr')], 'primary back: with its filter and cone');
$projects->editSensor('p', 'paracuellos1', ['type' => 'secondary']);
$projects->renameSensor('p', 'paracuellos1', 'para');
check(is_file("$dir/para-psr.filter-sur") && !is_file("$dir/paracuellos1-psr.filter-sur"), 'the filter of the missing primary follows a rename');
$projects->deleteSensor('p', 'para');
eq([], glob("$dir/para*"), 'and goes with the sensor');

// An x-psr.rdb of its own: BERTA gives it the primary range and the secondary cone.
copy("$dir/barajas.rdb", "$dir/solo-psr.rdb");
$projects->editSensor('p', 'solo-psr', ['cone_deg' => 33, 'range_nm' => 77]);
eq([33.0, 77.0], [$cone('solo-psr'), (float) $list()['solo-psr']['range_nm']], 'x-psr.rdb: what BERTA reads is what changed');

// The interface offers exactly the values the server takes.
$js = (string) file_get_contents(Config::root() . '/public/js/sensors.js');
foreach (['TYPES' => Projects::TYPES, 'USAGES' => Projects::USAGES] as $name => $values) {
    preg_match("/const $name = \\[(.*?)\\];/s", $js, $m);
    preg_match_all("/value: '([^']+)'/", $m[1] ?? '', $found);
    eq($values, $found[1], "$name: the same in the interface");
}

finish();
