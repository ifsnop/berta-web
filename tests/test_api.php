<?php
// The HTTP API, served by PHP's built-in server on a temporary data directory (PLAN phase 2).

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Queue;

$app = testApp();
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', Config::root() . '/public'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});

/** @return array{0: int, 1: mixed, 2: string, 3: array<string, string>} status, decoded JSON, raw body, headers */
function http(string $method, string $path, ?string $body = null): array
{
    global $port;
    $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 30,
        'header' => "Content-Type: application/json\r\n", 'content' => $body ?? '']]);
    $raw = (string) @file_get_contents("http://127.0.0.1:$port/$path", false, $context);
    $headers = [];
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
    }
    return [$status, json_decode($raw, true), $raw, $headers];
}

check(waitFor(fn () => 200 === http('GET', 'api/config.php')[0], 10), 'server answers');

[$code, $config] = http('GET', 'api/config.php');
eq(['min' => 0, 'max' => 400, 'step' => 10], $config['default_steps'], 'config: default steps');
eq('level', $config['default_grouping'], 'config: default grouping');

[$code, $sensors] = http('GET', 'api/sensors.php?p=SASSC');
eq(200, $code, 'sensors: 200');
$byName = array_column($sensors, null, 'name');
check(isset($byName['barajas'], $byName['paracuellos1-psr']), 'sensors listed');
foreach (['name', 'type', 'kind', 'usage', 'usage_group', 'psr', 'lat', 'lon', 'range_nm', 'cone_deg', 'origin', 'screening_ok', 'screening_version'] as $field) {
    check(array_key_exists($field, $byName['barajas']), "sensor field: $field");
}
check(!str_contains(json_encode($sensors), '/berta/'), 'no server paths in the sensor list');
check('secondary' === $byName['barajas']['kind'] && 'civil' === $byName['barajas']['usage_group'], 'barajas (sample): secondary, civil');
check('modes' === $byName['paracuellos1']['kind'] && 'civil en-route' === $byName['paracuellos1']['usage'], 'paracuellos1: Mode S, civil en-route');
eq('primary', $byName['paracuellos1-psr']['kind'], 'paracuellos1-psr: primary');
eq(404, http('GET', 'api/sensors.php?p=noexiste')[0], 'unknown project: 404');

[$code, $answer] = http('POST', 'api/jobs.php', '{"sensors":["barajas"],"multi":true}');
eq(400, $code, 'invalid job: 400');
check(isset($answer['error']), 'error message in JSON');
eq(400, http('POST', 'api/jobs.php', 'not json')[0], 'body not JSON: 400');
eq(405, http('PUT', 'api/jobs.php')[0], 'PUT: 405');

$job = ['project' => 'SASSC', 'sensors' => ['barajas', 'paracuellos1'], 'steps' => ['min' => 100, 'max' => 120, 'step' => 20],
    'mono' => true, 'multi' => true, 'cone' => false];
[$code, $level] = http('POST', 'api/jobs.php', json_encode($job + ['grouping' => 'level']));
eq(201, $code, 'job queued: 201');
eq([true, true], [$app->queue->job($level['id'])['level_first'], $app->queue->job($level['id'])['no_legend']], 'level_first and no_legend: true when not given');
eq(400, http('POST', 'api/jobs.php', json_encode($job + ['level_first' => 'si']))[0], 'level_first not boolean: 400');
[, $sensor] = http('POST', 'api/jobs.php', json_encode($job + ['grouping' => 'sensor']));
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 60);
proc_close($worker);

[$code, $jobs] = http('GET', 'api/jobs.php');
eq([Queue::FINISHED, Queue::FINISHED], array_map(fn ($j) => $j['status']['state'], $jobs), 'both jobs finished');
eq($sensor['id'], $jobs[0]['job']['id'], 'newest first');
[$code, $answer] = http('POST', 'api/jobs.php', json_encode($job + ['grouping' => 'level']));
eq([200, $level['id'], true, Queue::FINISHED], [$code, $answer['id'], $answer['reused'], $answer['state']], 'already calculated: 200 and that job');

$zipNames = function (string $id): array {
    [$code, , $raw, $headers] = http('GET', "api/download.php?id=$id");
    check(200 === $code && 'application/zip' === ($headers['content-type'] ?? ''), "ZIP of $id");
    $file = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($file, $raw);
    $zip = new ZipArchive();
    $zip->open($file);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $names[] = $stat['name'];
        if (str_ends_with($stat['name'], '.kmz')) {
            check(ZipArchive::CM_STORE === $stat['comp_method'], "stored, not recompressed: {$stat['name']}");
        }
    }
    $zip->close();
    unlink($file);
    sort($names);
    return $names;
};
$names = $zipNames($level['id']);
check(in_array('MONO/100/barajas-FL100.kmz', $names, true) && !in_array('MONO/barajas/barajas-FL100.kmz', $names, true),
    'ZIP grouped by level');
check(in_array('MULTI/baras_para1/100.kmz', $names, true), 'ZIP has the multi-radar');
$names = $zipNames($sensor['id']);
check(in_array('MONO/barajas/barajas-FL100.kmz', $names, true) && !in_array('MONO/100/barajas-FL100.kmz', $names, true),
    'ZIP grouped by sensor');
eq([], glob($app->paths->tmp() . '/*.zip'), 'temporary ZIPs removed');

// The ZIP is named after the saved selection with the job's sensors.
// The log of a job.
[$code, $log] = http('GET', "api/jobs.php?id={$level['id']}&log=1");
check(200 === $code && str_contains($log['log'], 'I> BERTA') && false === $log['truncated'], "a job's log: BERTA's stderr");
eq(404, http('GET', 'api/jobs.php?id=20000101-000000-000000-dead&log=1')[0], 'log of an unknown job: 404');
eq(400, http('GET', 'api/jobs.php?id=' . rawurlencode('../x') . '&log=1')[0], 'log with a bad id: 400');

$zipName = fn (): string => http('GET', "api/download.php?id={$level['id']}")[3]['content-disposition'];
eq("attachment; filename=\"berta-{$level['id']}.zip\"; filename*=UTF-8''berta-{$level['id']}.zip", $zipName(), 'ZIP name without a selection');
[, $saved] = http('POST', 'api/selections.php', '{"name":"Málaga 1","sensors":["paracuellos1","barajas"]}');
eq("attachment; filename=\"berta-M_laga_1-{$level['id']}.zip\"; filename*=UTF-8''berta-M%C3%A1laga_1-{$level['id']}.zip", $zipName(), 'ZIP name with the selection');
http('DELETE', "api/selections.php?id={$saved['id']}");

[$code, , $raw] = http('GET', "api/download.php?id={$level['id']}&f=" . rawurlencode('MULTI/baras_para1/100.kmz'));
check(200 === $code && strlen($raw) > 1000, 'single KMZ download');
foreach (['../job.json', '../../../../etc/passwd', '/etc/passwd', 'MULTI/../../status.json'] as $evil) {
    eq(404, http('GET', "api/download.php?id={$level['id']}&f=" . rawurlencode($evil))[0], "outside output/: $evil");
}
eq(400, http('GET', 'api/download.php?id=' . rawurlencode('../../x'))[0], 'bad job id: 400');

[$code, $answer] = http('DELETE', "api/jobs.php?id={$level['id']}");
check(200 === $code && ($answer['deleted'] ?? null) === $level['id'], 'finished job deleted');
eq(404, http('DELETE', "api/jobs.php?id={$level['id']}")[0], 'deleted job is gone');

// Projects and project sensors.
[$code, $list] = http('GET', 'api/projects.php');
eq([['name' => 'SASSC', 'description' => 'Datos de SASSC (solo lectura)', 'readonly' => true]], $list, 'only SASSC at first');
[$code, $created] = http('POST', 'api/projects.php', '{"name":"demo","description":"Prueba"}');
check(201 === $code && 'demo' === $created['name'], 'project created: 201');
eq(409, http('POST', 'api/projects.php', '{"name":"demo"}')[0], 'duplicate project: 409');
eq(409, http('POST', 'api/projects.php', '{"name":"sassc"}')[0], 'project called sassc: 409');
eq(400, http('POST', 'api/projects.php', '{"name":"../x"}')[0], 'invalid project name: 400');
eq(400, http('POST', 'api/projects.php', '{"name":5}')[0], 'name not a string: 400');
eq(409, http('PATCH', 'api/sensors.php?p=SASSC&s=barajas', '{"range_nm":100}')[0], 'SASSC sensors read-only: 409');
eq(409, http('DELETE', 'api/projects.php?p=SASSC')[0], 'SASSC cannot be deleted: 409');
eq(404, http('PATCH', 'api/sensors.php?p=demo&s=noexiste', '{"range_nm":100}')[0], 'unknown sensor: 404');
eq(400, http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"range_nm":"100"}')[0], 'range not a number: 400');
eq(400, http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"range_nm":600}')[0], 'range over 500: 400');
[$code, $list] = http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"range_nm":90}');
$b = array_column($list, null, 'name')['barajas'];
check(200 === $code && 90 == $b['range_nm'] && 'sassc-modified' === $b['origin'] && 'barajas' === $b['hides'], 'range changed through the API');
check(null !== $b['original_range_nm'], 'original range in the list');
[$code, $list] = http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"cone_deg":30,"type":"primary","usage":"military"}');
$b = array_column($list, null, 'name')['barajas'];
eq([200, 30, 'primary', 'military'], [$code, $b['cone_deg'], $b['kind'], $b['usage_group']], 'cone, type and usage changed through the API');
eq(400, http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"cone_deg":91}')[0], 'cone over 90: 400');
http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"type":"ModeS"}');
eq(409, http('PATCH', 'api/sensors.php?p=demo&s=alcolea', '{"name":"otro"}')[0], 'SASSC sensor cannot be renamed: 409');
[$code, $list] = http('PATCH', 'api/sensors.php?p=demo&s=barajas', '{"name":"barajas2"}');
$names = array_column($list, 'name');
check(in_array('barajas2', $names, true) && in_array('barajas', $names, true), 'renamed; SASSC barajas shows again');
[$code, $list] = http('DELETE', 'api/sensors.php?p=demo&s=barajas2');
check(200 === $code && !in_array('barajas2', array_column($list, 'name'), true), 'project sensor deleted');
http('PATCH', 'api/sensors.php?p=demo&s=erillas', '{"range_nm":50}');
// Filters of a sensor.
$filterUrl = 'api/filters.php?p=demo&s=paracuellos1';
eq(409, http('POST', 'api/filters.php?p=SASSC&s=paracuellos1', '{"label":"x","text":"0, 10, 0, 90, 0, 10"}')[0], 'SASSC filters read-only: 409');
[$code, $answer] = http('POST', $filterUrl, '{"label":"mal","text":"60, 20, 0, 90, 0, 100"}');
check(422 === $code && str_starts_with($answer['error'], 'línea 1'), 'malformed filter: 422 with BERTA\'s message');
[$code, $list] = http('POST', $filterUrl, '{"label":"sur","sectors":[[20,60,150,210,0,400]]}');
$p1 = array_column($list, null, 'name')['paracuellos1'];
eq([201, 'sassc-modified', ['paracuellos1.filter-sur']], [$code, $p1['origin'], array_column($p1['filters'], 'name')], 'filter added: 201, the sensor copied');
eq(409, http('POST', $filterUrl, '{"label":"sur","text":"0, 10, 0, 90, 0, 10"}')[0], 'filter exists: 409');
[$code, $list] = http('PUT', $filterUrl, '{"label":"sur-2","old_label":"sur","text":"# a\n0, 10, 0, 90, 0, 10\n"}');
eq([200, ['paracuellos1.filter-sur-2']], [$code, array_column(array_column($list, null, 'name')['paracuellos1']['filters'], 'name')], 'replaced and renamed');
eq([200, "# a\n0, 10, 0, 90, 0, 10\n"], [http('GET', "$filterUrl&label=sur-2")[0], http('GET', "$filterUrl&label=sur-2")[1]['text']], 'its text');
[$code, $queued] = http('POST', 'api/jobs.php', json_encode(['project' => 'demo', 'sensors' => ['paracuellos1'], 'mono' => true,
    'steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'filters' => ['paracuellos1' => 'paracuellos1.filter-sur-2']]));
eq([201, ['paracuellos1' => 'paracuellos1.filter-sur-2']], [$code, array_column(http('GET', 'api/jobs.php')[1], 'job', null)[0]['filters'] ?? null],
    'a job with a filter, given back in its data');
[$code, $list] = http('DELETE', "$filterUrl&label=sur-2");
eq([200, []], [$code, array_column(array_column($list, null, 'name')['paracuellos1']['filters'], 'name')], 'filter deleted');
eq(404, http('DELETE', "$filterUrl&label=sur-2")[0], 'deleted filter: 404');
http('DELETE', "api/jobs.php?id={$queued['id']}");

[$code] = http('POST', 'api/projects.php?p=demo&action=reset');
eq(200, $code, 'project reset');
eq(array_column(http('GET', 'api/sensors.php?p=SASSC')[1], 'name'), array_column(http('GET', 'api/sensors.php?p=demo')[1], 'name'),
    'reset project lists the SASSC sensors');
[$code, $renamed] = http('PATCH', 'api/projects.php?p=demo', '{"name":"demo2","description":"Otra"}');
check(200 === $code && 'demo2' === $renamed['name'] && 'Otra' === $renamed['description'], 'project renamed');
eq(['SASSC', 'demo2'], array_column(http('GET', 'api/projects.php')[1], 'name'), 'project list');
eq(200, http('DELETE', 'api/projects.php?p=demo2')[0], 'project deleted');
eq(404, http('GET', 'api/sensors.php?p=demo2')[0], 'deleted project: 404');

// Saved selections (global).
eq([200, []], array_slice(http('GET', 'api/selections.php'), 0, 2), 'selections: none at first');
[$code, $sel, $raw] = http('POST', 'api/selections.php', '{"name":"drna centro","sensors":["paracuellos1","barajas"]}');
check(str_contains($raw, '"filters":{}'), 'a selection without filters: filters {}');
eq(201, $code, 'selection created: 201');
eq(['barajas', 'paracuellos1'], $sel['sensors'], 'selection sensors sorted');
eq(409, http('POST', 'api/selections.php', '{"name":"DRNA Centro"}')[0], 'selection name taken: 409');
eq(400, http('POST', 'api/selections.php', '{"name":"x","sensors":["../x"]}')[0], 'invalid sensor in a selection: 400');
eq(400, http('POST', 'api/selections.php', '{"sensors":[]}')[0], 'selection without a name: 400');
[$code, $sel2] = http('PATCH', "api/selections.php?id={$sel['id']}", '{"sensors":["alcolea","barajas","madrid"]}');
eq([200, ['alcolea', 'barajas', 'madrid'], 'drna centro'], [$code, $sel2['sensors'], $sel2['name']], 'selection sensors replaced, name kept');
[$code, $sel2] = http('PATCH', "api/selections.php?id={$sel['id']}", '{"name":"DRNA centro"}');
eq([200, 'DRNA centro', ['alcolea', 'barajas', 'madrid']], [$code, $sel2['name'], $sel2['sensors']], 'selection renamed, sensors kept');
eq(['DRNA centro'], array_column(http('GET', 'api/selections.php')[1], 'name'), 'selections listed');
eq(404, http('PATCH', 'api/selections.php?id=0123456789ab', '{"name":"y"}')[0], 'unknown selection: 404');
eq(400, http('DELETE', 'api/selections.php?id=..%2Fx')[0], 'invalid selection id: 400');
eq(200, http('DELETE', "api/selections.php?id={$sel['id']}")[0], 'selection deleted');
eq(404, http('DELETE', "api/selections.php?id={$sel['id']}")[0], 'deleting it again: 404');

finish();
