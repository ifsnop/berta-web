<?php
// Uploading v2 screenings (PLAN phase 4), through the HTTP API on PHP's built-in server.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Config;
use BertaWeb\Queue;

$app = testApp();
$sample = Config::root() . '/berta/spain.tsk/radar_data.rbk';
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=8M', '-d', 'post_max_size=9M', '-S', "127.0.0.1:$port",
    '-t', Config::root() . '/public'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});

/** POSTs one file as multipart field 'screening'. @return array{0: int, 1: mixed} */
function upload(string $path, string $content, string $fileName = 'radar.scr'): array
{
    global $port;
    $boundary = 'b' . bin2hex(random_bytes(8));
    $body = "--$boundary\r\nContent-Disposition: form-data; name=\"screening\"; filename=\"$fileName\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n$content\r\n--$boundary--\r\n";
    $context = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'timeout' => 60,
        'header' => "Content-Type: multipart/form-data; boundary=$boundary\r\n", 'content' => $body]]);
    $raw = (string) @file_get_contents("http://127.0.0.1:$port/api/$path", false, $context);
    preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), json_decode($raw, true)];
}

function files(string $dir): array
{
    $list = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    sort($list);
    return $list;
}

check(waitFor(function () use ($port) {
    return false !== @file_get_contents("http://127.0.0.1:$port/api/config.php");
}, 10), 'server answers');
$config = json_decode((string) file_get_contents("http://127.0.0.1:$port/api/config.php"), true);
eq(8 * 1024 * 1024, $config['upload_max_bytes'], 'upload limit: the smallest of berta-web and PHP');

$app->projects->create('subidas');
$sensorsDir = $app->paths->project('subidas') . '/sensors';
$good = (string) file_get_contents("$sample/sesolles_EGM96_k.scr");

// Version 1, malformed obstacle, not a screening: rejected with BERTA's message, nothing left.
[$code, $answer] = upload('sensors.php?p=subidas', (string) file_get_contents("$sample/barajas.scr"), 'barajas.scr');
check(422 === $code && str_contains($answer['error'], 'Version 2'), 'version 1 rejected: 422 with the reason');
check(str_contains($answer['error'], 'barajas.scr') && !str_contains($answer['error'], '/tmp'), "the message names the user's file, not a server path");
$lines = explode("\n", $good);
$lines[14] = '1.5 xx';
[$code, $answer] = upload('sensors.php?p=subidas', implode("\n", $lines), 'roto.scr');
check(422 === $code && str_contains($answer['error'], 'mal formado en el registro 15'), 'malformed obstacle rejected: 422 with the record');
[$code] = upload('sensors.php?p=subidas', "hola\n", 'hola.txt');
eq(422, $code, 'not a screening: 422');
eq([], files($sensorsDir), 'no files in the project after rejections');
eq([], files($app->paths->tmp()), 'no files left in data/tmp');

// SASSC and unknown projects.
eq(409, upload('sensors.php?p=SASSC', $good)[0], 'SASSC: 409');
eq(404, upload('sensors.php?p=noexiste', $good)[0], 'unknown project: 404');

// A good one.
[$code, $answer] = upload('sensors.php?p=subidas', $good, 'sesolles_EGM96_k.scr');
eq(201, $code, 'v2 screening uploaded: 201');
eq('exp_le_sesolles', $answer['name'], "name from the screening's Site");
eq(null, $answer['hides'], 'hides nothing');
eq(['exp_le_sesolles.rdb', 'exp_le_sesolles.scr'], files($sensorsDir), 'rdb and scr in the project');
$listed = array_column($answer['sensors'], null, 'name')['exp_le_sesolles'] ?? null;
check(null !== $listed && 'uploaded' === $listed['origin'] && $listed['screening_ok'], 'listed as uploaded, with its screening');
eq(sha1($good), sha1_file("$sensorsDir/exp_le_sesolles.scr"), 'screening stored as uploaded');
eq([], files($app->paths->tmp()), 'no files left in data/tmp');

// Same name again: 409 with the name, then replace=1.
[$code, $answer] = upload('sensors.php?p=subidas', $good);
check(409 === $code && 'exp_le_sesolles' === ($answer['name'] ?? null), 'existing sensor: 409 with its name');
$before = filemtime("$sensorsDir/exp_le_sesolles.rdb");
[$code, $answer] = upload('sensors.php?p=subidas&replace=1', $good);
check(201 === $code && true === $answer['replaced'], 'replace=1 replaces it');

// A screening whose Site matches a SASSC sensor hides it.
$asBarajas = preg_replace('/^Site .*$/m', 'Site BARAJAS', $good);
[$code, $answer] = upload('sensors.php?p=subidas', $asBarajas, 'barajas-v2.scr');
check(201 === $code && 'barajas' === $answer['name'] && 'barajas' === $answer['hides'], 'Site BARAJAS hides SASSC barajas');
$b = array_column($answer['sensors'], null, 'name')['barajas'];
check('uploaded' === $b['origin'] && 250 == $b['range_nm'], 'barajas is the uploaded one (range 250)');
check(!isset(array_column($answer['sensors'], null, 'name')['barajas-psr']), "SASSC barajas-psr is hidden too (same .rdb)");

// A user may call it ...-psr.
$asPsr = preg_replace('/^Site .*$/m', 'Site Paracuellos1-PSR', $good);
[$code, $answer] = upload('sensors.php?p=subidas', $asPsr);
check(201 === $code && 'paracuellos1-psr' === $answer['name'] && 'paracuellos1-psr' === $answer['hides'], 'Site ...-PSR hides the SASSC primary');
check(isset(array_column($answer['sensors'], null, 'name')['paracuellos1']), 'the SASSC secondary paracuellos1 stays');

// Too large.
$big = str_repeat("x\n", 8 * 1024 * 1024);
eq(413, upload('sensors.php?p=subidas', $big)[0], 'over upload_max_filesize: 413');

// It can be calculated.
$id = $app->queue->enqueue(['project' => 'subidas', 'sensors' => ['exp_le_sesolles', 'paracuellos1-psr'],
    'steps' => ['min' => 100, 'max' => 100, 'step' => 1], 'mono' => true, 'multi' => true, 'grouping' => 'sensor']);
$worker = startPhp('bin/berta-worker.php', ['--until-empty']);
waitFor(fn () => !proc_get_status($worker)['running'], 90);
proc_close($worker);
eq(Queue::FINISHED, $app->queue->status($id)['state'], 'job with uploaded sensors finished');
$out = $app->paths->job($id) . '/output';
check(is_file("$out/MONO/exp_le_sesolles/exp_le_sesolles-FL100.kmz"), 'KMZ of the uploaded sensor');
check(is_file("$out/MONO/paracuellos1-psr/paracuellos1-psr-FL100.kmz"), 'KMZ of the uploaded ...-psr sensor');

finish();
