<?php
// Checks against the submodule's BERTA everything berta-web takes for granted (docs/BERTA-INTERFACE.md).
// When BERTA is updated and this fails, the contract changed: adapt the docs and the code.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\BertaError;
use BertaWeb\Config;
use BertaWeb\Files;

$app = testApp();
$berta = $app->berta;
$sample = Config::root() . '/berta/spain.tsk';
$rbk = "$sample/radar_data.rbk";
$work = $app->paths->tmp() . '/contract';
mkdir($work, 0777, true);

// §2: -l --json.
$sensors = $berta->listSensors($sample);
$byName = array_column($sensors, null, 'nombre');
check(isset($byName['barajas'], $byName['paracuellos1'], $byName['paracuellos1-psr']), 'sample sensors listed, with -psr');
foreach (['nombre', 'identificador', 'tipo', 'psr', 'lat', 'lon', 'altitud_terreno_m', 'alcance_nm', 'cono_grados', 'rdb',
    'screening', 'screening_existe', 'screening_version'] as $field) {
    check(array_key_exists($field, $byName['paracuellos1-psr']), "-l --json field: $field");
}
eq(true, $byName['paracuellos1-psr']['psr'], 'psr flag');
eq("$rbk/paracuellos1.rdb", $byName['paracuellos1-psr']['rdb'], 'x-psr comes from x.rdb, absolute path');
eq("$rbk/barajas.scr", $byName['barajas']['screening'], 'screening resolved and absolute');
eq(array_column($sensors, 'nombre'), (function (array $n) { sort($n); return $n; })(array_column($sensors, 'nombre')), 'sorted by name');
mkdir("$work/empty");
eq([], $berta->listSensors("$work/empty"), 'empty directory lists as []');
throws(fn () => $berta->listSensors("$work/missing"), BertaError::class, 'missing directory is an error');

// §2: x-psr.rdb wins over the primary of x.rdb, with an N> warning.
mkdir("$work/psr");
symlink("$rbk/paracuellos1.rdb", "$work/psr/paracuellos1.rdb");
copy("$rbk/barajas.rdb", "$work/psr/paracuellos1-psr.rdb");
symlink("$rbk/barajas.scr", "$work/psr/barajas.scr");
[$code, $out, $err] = $berta->run(['-l', '--json', '-d', "$work/psr"], ['BERTA_JIT' => '0']);
$psr = array_column(json_decode($out, true) ?? [], null, 'nombre');
eq("$work/psr/paracuellos1-psr.rdb", $psr['paracuellos1-psr']['rdb'] ?? null, 'x-psr.rdb wins');
check(1 === preg_match('/ N> .*paracuellos1-psr/', $err), 'N> warning names the repeated sensor');

// §3: -k validates and writes nothing on error.
mkdir("$work/k");
$imported = $berta->importScreening("$rbk/sesolles_EGM96_k.scr", "$work/k");
eq('exp_le_sesolles', $imported['nombre'], '-k: name from Site');
check(is_file("$work/k/exp_le_sesolles.rdb") && is_file("$work/k/exp_le_sesolles.scr"), '-k writes .rdb and .scr');
check(str_contains((string) file_get_contents("$work/k/exp_le_sesolles.rdb"), 'screening: "exp_le_sesolles.scr"'),
    '-k: .rdb names the screening without a path');
mkdir("$work/k1");
throws(fn () => $berta->importScreening("$rbk/barajas.scr", "$work/k1"), BertaError::class, '-k rejects a v1 screening', 'v2');
eq(['.', '..'], scandir("$work/k1"), '-k writes nothing on error');

// §4: --progress markers, -2 without MONO/, --mono-layout, cache with fingerprint.
$job = ['sensors' => ['barajas', 'paracuellos1'], 'steps' => ['min' => 100, 'max' => 120, 'step' => 20],
    'mono' => false, 'multi' => true, 'cone' => false, 'grouping' => 'level'];
$calc = function (array $job, string $dir) use ($berta, $app, $rbk): array {
    mkdir("$dir/input/radar_data.rbk", 0777, true);
    foreach (['barajas', 'paracuellos1'] as $s) {
        symlink("$rbk/$s.rdb", "$dir/input/radar_data.rbk/$s.rdb");
    }
    $args = array_slice($berta->calculationArgs($job, $dir, $app->paths->cache()), 3); // without setsid php main.php
    return $berta->run($args, [], $dir);
};
[$code, $out] = $calc($job, "$work/c1");
eq(0, $code, 'calculation exit 0');
$lines = array_values(array_filter(explode("\n", $out)));
eq('BERTA-NIVELES 2', implode(' ', array_slice(explode(' ', $lines[0] ?? ''), 0, 2)), 'first marker: BERTA-NIVELES <levels>');
check([] === array_filter($lines, fn ($l) => 1 !== preg_match('/^BERTA-(NIVELES \d+ \d+|TRABAJANDO \d+( \S+)?|MULTI \d+ \d+ \d+|NIVEL-TERMINADO \d+)$/', $l)),
    'stdout holds only markers');
eq(2, count(array_filter($lines, fn ($l) => str_starts_with($l, 'BERTA-NIVEL-TERMINADO'))), 'one NIVEL-TERMINADO per level');
foreach (['100', '120'] as $fl) {
    $steps = array_values(array_filter($lines, fn ($l) => str_starts_with($l, "BERTA-MULTI $fl ")));
    eq(["BERTA-MULTI $fl 0 4", "BERTA-MULTI $fl 4 4"], [$steps[0] ?? null, end($steps)], "FL$fl: BERTA-MULTI from 0 to twice the radars");
}
check(!is_dir("$work/c1/output/MONO"), '-2 without -1: no MONO/');
eq(['MULTI/baras_para1/100.kmz', 'MULTI/baras_para1/120.kmz'], array_column(Files::listFiles("$work/c1/output", 'kmz'), 'path'),
    'multi-radar KMZ per level');
check([] !== glob($app->paths->cache() . '/barajas/barajas-FL100-????????.json.gz'), 'cache name carries the fingerprint');

// §4: --no-legend, also in the processes of -j auto.
[$code] = $calc(array_merge($job, ['no_legend' => true]), "$work/c-no-legend");
eq(0, $code, '--no-legend: exit 0');
$inKmz = function (string $dir, string $fl): array {
    $zip = new ZipArchive();
    $zip->open("$dir/output/MULTI/baras_para1/$fl.kmz");
    $names = array_map(fn (int $i): string => (string) $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
    $kml = (string) $zip->getFromName(array_values(preg_grep('/\.kml$/', $names))[0]);
    return [in_array('leyenda.png', $names, true), str_contains($kml, '<ScreenOverlay')];
};
foreach (['100', '120'] as $fl) {
    eq([true, true], $inKmz("$work/c1", $fl), "FL$fl: legend in the KMZ by default");
    eq([false, false], $inKmz("$work/c-no-legend", $fl), "FL$fl: none with --no-legend");
}

// §4: --level-first, W17: every KML document name starts with its level; multi-radar ones lose "Multi N radares:".
[$code] = $calc(array_merge($job, ['level_first' => true, 'mono' => true]), "$work/c-level-first");
eq(0, $code, '--level-first: exit 0');
$docName = function (string $file): string {
    $zip = new ZipArchive();
    $zip->open($file);
    $names = array_map(fn (int $i): string => (string) $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
    $kml = (string) $zip->getFromName(array_values(preg_grep('/\.kml$/', $names))[0]);
    preg_match('#<Document>\s*<name>(.*?)</name>#s', $kml, $m);
    return html_entity_decode(trim(str_replace(['<![CDATA[', ']]>'], '', $m[1] ?? '')));
};
$multi = $docName("$work/c-level-first/output/MULTI/baras_para1/100.kmz");
check(str_starts_with($multi, 'FL100 · ') && !str_contains($multi, 'radares:'), "multi-radar name starts with the level: $multi");
$mono = $docName("$work/c-level-first/output/MONO/100/barajas-FL100.kmz");
check(str_starts_with($mono, 'FL100 · barajas'), "single-radar name starts with the level: $mono");
check(!str_starts_with($docName("$work/c1/output/MULTI/baras_para1/100.kmz"), 'FL'), 'without the option: names as before');

foreach (['level' => ['100', '120'], 'sensor' => ['barajas', 'paracuellos1']] as $grouping => $dirs) {
    [$code] = $calc(array_merge($job, ['mono' => true, 'grouping' => $grouping]), "$work/c-$grouping");
    $mono = array_values(array_diff(scandir("$work/c-$grouping/output/MONO") ?: [], ['.', '..']));
    eq($dirs, $mono, "--mono-layout $grouping");
}

// §4: a calculation with no .rdb fails with an empty stdout.
mkdir("$work/none/input/radar_data.rbk", 0777, true);
[$code, $out, $err] = $berta->run(['-r', 'barajas', '-s', '100', '-2', '-d', "$work/none/input", '-O', "$work/none/output",
    '--progress'], [], "$work/none");
check(0 !== $code && '' === $out && null !== BertaWeb\Berta::lastError($err), 'no .rdb: exit ≠ 0, E>, empty stdout');

// filters.md §4: 'filtros' in every sensor, a malformed filter listed with its error, -F.
check([] === array_filter($sensors, fn (array $s): bool => !is_array($s['filtros'] ?? null)), "'filtros' in every sensor");
mkdir("$work/f/input/radar_data.rbk", 0777, true);
foreach (['barajas', 'paracuellos1'] as $s) {
    symlink("$rbk/$s.rdb", "$work/f/input/radar_data.rbk/$s.rdb");
}
file_put_contents("$work/f/input/radar_data.rbk/barajas.filter-este", "0, 300, 0, 180, 0, 400\n");
file_put_contents("$work/f/input/radar_data.rbk/barajas.filter-mal", "60, 20, 0, 90, 0, 100\n");
$listed = array_column(array_column($berta->listSensors("$work/f/input"), null, 'nombre')['barajas']['filtros'], null, 'nombre');
eq([null, 1], [$listed['barajas.filter-este']['error'], count($listed['barajas.filter-este']['sectores'])], 'a valid filter: no error, its sectors');
check(str_starts_with((string) $listed['barajas.filter-mal']['error'], 'línea 1: ') && [] === $listed['barajas.filter-mal']['sectores'],
    'a malformed filter: "línea N: …", no sectors');
$filtered = array_merge($job, ['steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'mono' => true]);
$run = fn (array $j): array => $berta->run(array_slice($berta->calculationArgs($j, "$work/f", $app->paths->cache()), 3), [], "$work/f");
[$code, $out, $err] = $run($filtered + ['filters' => ['barajas' => 'barajas.filter-nada']]);
check(0 !== $code && '' === $out && str_contains((string) BertaWeb\Berta::lastError($err), 'barajas.filter-este'),
    '-F with an unknown filter: exit ≠ 0, nothing on stdout, E> listing the filters there are');
[$code] = $run($filtered + ['filters' => ['barajas' => 'barajas.filter-este']]);
$kml = function (string $file): string {
    $zip = new ZipArchive();
    $zip->open($file);
    return (string) $zip->getFromIndex(0);
};
$mono = $kml("$work/f/output/MONO/100/barajas-FL100.kmz");
check(0 === $code && str_contains($mono, 'barajas.filter-este'), '-F: exit 0, the filter named in the KML');
$unfiltered = $kml("$work/c-level/output/MONO/100/barajas-FL100.kmz");
check(strlen($mono) < strlen($unfiltered) && !str_contains($unfiltered, '.filter'), 'the filtered coverage is smaller');

// filters.md §1: rho is distance on the ground, also high up (as slant range, 26 NM would cut at 25.2 at FL400).
file_put_contents("$work/f/input/radar_data.rbk/barajas.filter-cerca", "0, 26, 0, 360, 0, 400\n");
[$code] = $run(array_merge($filtered, ['steps' => ['min' => 400, 'max' => 400, 'step' => 1], 'filters' => ['barajas' => 'barajas.filter-cerca']]));
$b = array_column($berta->listSensors("$work/f/input"), null, 'nombre')['barajas'];
preg_match_all('/(-?\d+\.\d+),(-?\d+\.\d+)(?:,|\s|<)/', $kml("$work/f/output/MONO/400/barajas-FL400.kmz"), $points, PREG_SET_ORDER);
$near = INF;
foreach ($points as [, $lon, $lat]) {
    [$lon, $lat] = [(float) $lon, (float) $lat];
    $h = sin(deg2rad($lat - $b['lat']) / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad($b['lat'])) * sin(deg2rad($lon - $b['lon']) / 2) ** 2;
    $near = min($near, 2 * 6371.0088 * asin(sqrt($h)) / 1.852);
}
check(0 === $code && abs($near - 26) < 0.15, sprintf('a filter up to 26 NM leaves nothing nearer on the ground at FL400: %.2f NM', $near));

// §4: SIGTERM to the group stops BERTA and its -j processes; exit 255.
mkdir("$work/long/input/radar_data.rbk", 0777, true);
foreach (glob("$rbk/*.rdb") as $rdb) {
    symlink($rdb, "$work/long/input/radar_data.rbk/" . basename($rdb));
}
$long = array_merge($job, ['sensors' => ['alcolea', 'barajas', 'canchoblanco', 'erillas', 'monflorite', 'paracuellos1',
    'paracuellos2', 'sesolles', 'valdespina', 'valladolid'], 'steps' => ['min' => 0, 'max' => 400, 'step' => 10], 'mono' => true]);
$args = $berta->calculationArgs($long, "$work/long", "$work/long/cache");
$process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, "$work/long");
$pid = proc_get_status($process)['pid'];
stream_set_blocking($pipes[1], false);
waitFor(function () use ($pipes) { return str_contains((string) fread($pipes[1], 65536), 'BERTA-TRABAJANDO'); }, 30);
eq($pid, posix_getpgid($pid), 'setsid: the PID is the process group');
$t = microtime(true);
posix_kill(-$pid, SIGTERM);
waitFor(fn () => !proc_get_status($process)['running'], 15);
$status = proc_get_status($process);
check(!$status['running'], sprintf('stopped by SIGTERM in %.1f s', microtime(true) - $t));
eq(255, $status['exitcode'], 'cancelled BERTA exits 255');
check(waitFor(fn () => [] === bertaPids("$work/long"), 5), 'no BERTA processes left');

finish();
