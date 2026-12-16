<?php
// GET api/sensors.php?p=<project> → the project's effective sensors (phase 2: only SASSC).

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

handle([
    'GET' => function (BertaWeb\App $app): array {
        $project = $_GET['p'] ?? BertaWeb\Sensors::SASSC;
        $sensors = [];
        foreach ($app->sensors->forProject((string) $project) as $s) {
            $sensors[] = [
                'name' => $s['nombre'],
                'identifier' => $s['identificador'],
                'type' => $s['tipo'],
                'psr' => (bool) $s['psr'],
                'lat' => (float) $s['lat'],
                'lon' => (float) $s['lon'],
                'range_nm' => $s['alcance_nm'],
                'cone_deg' => $s['cono_grados'],
                'rdb' => basename((string) $s['rdb']),
                'origin' => $s['origin'],
                'screening_ok' => (bool) $s['screening_existe'],
                'screening_version' => $s['screening_version'],
            ];
        }
        return $sensors;
    },
]);
