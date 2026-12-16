<?php
// GET    api/sensors.php?p=<project>            → the project's effective sensors
// PATCH  api/sensors.php?p=&s=<sensor>          → {range_nm} change the range (a SASSC sensor is copied into the
//                                                 project first) or {name} rename a project sensor's .rdb
// DELETE api/sensors.php?p=&s=<sensor>          → delete a project sensor (the SASSC one it hid shows again)
// POST   api/sensors.php?p=[&replace=1]         → multipart field 'screening': add a sensor from a v2 screening
//                                                 → 201 {name, hides, replaced, sensors}; 409 {error, name} if the
//                                                 project has it already (repeat with replace=1); 422 if BERTA
//                                                 rejects the file; 413 if it is too large

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;
use BertaWeb\Sensors;

/** @return list<array<string, mixed>> */
function sensorList(App $app, string $project): array
{
    $sensors = [];
    foreach ($app->sensors->forProject($project) as $s) {
        $sensors[] = [
            'name' => $s['nombre'],
            'base' => $s['base'],
            'identifier' => $s['identificador'],
            'type' => $s['tipo'],
            'kind' => Sensors::kind($s),
            'usage' => $s['usage'],
            'usage_group' => Sensors::usageGroup($s['usage']),
            'psr' => (bool) $s['psr'],
            'lat' => (float) $s['lat'],
            'lon' => (float) $s['lon'],
            'range_nm' => $s['alcance_nm'],
            'original_range_nm' => $s['original_range_nm'] ?? null,
            'cone_deg' => $s['cono_grados'],
            'origin' => $s['origin'],
            'hides' => $s['hides'],
            'screening_ok' => (bool) $s['screening_existe'],
            'screening_version' => $s['screening_version'],
        ];
    }
    return $sensors;
}

handle([
    'GET' => fn (App $app) => sensorList($app, (string) ($_GET['p'] ?? Sensors::SASSC)),
    'PATCH' => function (App $app): array {
        $project = param('p');
        $sensor = param('s');
        $body = jsonBody();
        if (array_key_exists('range_nm', $body)) {
            if (!is_int($body['range_nm']) && !is_float($body['range_nm'])) {
                throw new InvalidRequest('range_nm must be a number');
            }
            $app->projects->setRange($project, $sensor, (float) $body['range_nm']);
        } elseif (null !== ($name = stringField($body, 'name'))) {
            $app->projects->renameSensor($project, $sensor, $name);
        } else {
            throw new InvalidRequest('Give range_nm or name');
        }
        return sensorList($app, $project);
    },
    'POST' => function (App $app): array {
        $project = param('p');
        $max = $app->config->int('upload_max_mb') * 1024 * 1024;
        $upload = $_FILES['screening'] ?? null;
        if (null === $upload) {
            // PHP drops the whole body when it is over post_max_size.
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                throw new InvalidRequest('The file is too large (limit ' . ini_get('post_max_size') . ')', 413);
            }
            throw new InvalidRequest("Missing file: field 'screening'");
        }
        if (!is_string($upload['tmp_name'] ?? null)) {
            throw new InvalidRequest('Send one file');
        }
        switch ($upload['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new InvalidRequest('The file is too large (limit ' . ini_get('upload_max_filesize') . ')', 413);
            case UPLOAD_ERR_NO_FILE:
                throw new InvalidRequest("Missing file: field 'screening'");
            default:
                throw new RuntimeException("Upload failed (PHP error {$upload['error']})");
        }
        if ($upload['size'] > $max) {
            throw new InvalidRequest('The file is too large (limit ' . $app->config->int('upload_max_mb') . ' MB)', 413);
        }
        if (!is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidRequest('Not an uploaded file');
        }
        $result = $app->projects->uploadScreening($project, $upload['tmp_name'], (string) $upload['name'],
            '1' === ($_GET['replace'] ?? null));
        return ['status' => 201, 'body' => $result + ['sensors' => sensorList($app, $project)]];
    },
    'DELETE' => function (App $app): array {
        $app->projects->deleteSensor(param('p'), param('s'));
        return sensorList($app, param('p'));
    },
]);
