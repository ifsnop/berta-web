<?php
// GET    api/sensors.php?p=<project>            → the project's effective sensors
// PATCH  api/sensors.php?p=&s=<sensor>          → {range_nm} change the range (a SASSC sensor is copied into the
//                                                 project first) or {name} rename a project sensor's .rdb
// DELETE api/sensors.php?p=&s=<sensor>          → delete a project sensor (the SASSC one it hid shows again)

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
    'DELETE' => function (App $app): array {
        $app->projects->deleteSensor(param('p'), param('s'));
        return sensorList($app, param('p'));
    },
]);
