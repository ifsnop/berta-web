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
foreach (['name', 'type', 'psr', 'lat', 'lon', 'range_nm', 'cone_deg', 'origin', 'screening_ok', 'screening_version'] as $field) {
    check(array_key_exists($field, $byName['barajas']), "sensor field: $field");
}
check(!str_contains(json_encode($sensors), '/berta/'), 'no server paths in the sensor list');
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
[, $sensor] = http('POST', 'api/jobs.php', json_encode($job + ['grouping' => 'sensor']));
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 60);
proc_close($worker);

[$code, $jobs] = http('GET', 'api/jobs.php');
eq([Queue::FINISHED, Queue::FINISHED], array_map(fn ($j) => $j['status']['state'], $jobs), 'both jobs finished');
eq($sensor['id'], $jobs[0]['job']['id'], 'newest first');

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

[$code, , $raw] = http('GET', "api/download.php?id={$level['id']}&f=" . rawurlencode('MULTI/baras_para1/100.kmz'));
check(200 === $code && strlen($raw) > 1000, 'single KMZ download');
foreach (['../job.json', '../../../../etc/passwd', '/etc/passwd', 'MULTI/../../status.json'] as $evil) {
    eq(404, http('GET', "api/download.php?id={$level['id']}&f=" . rawurlencode($evil))[0], "outside output/: $evil");
}
eq(400, http('GET', 'api/download.php?id=' . rawurlencode('../../x'))[0], 'bad job id: 400');

[$code, $answer] = http('DELETE', "api/jobs.php?id={$level['id']}");
check(200 === $code && ($answer['deleted'] ?? null) === $level['id'], 'finished job deleted');
eq(404, http('DELETE', "api/jobs.php?id={$level['id']}")[0], 'deleted job is gone');

finish();
