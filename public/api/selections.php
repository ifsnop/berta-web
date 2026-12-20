<?php
// Saved sensor selections, global (not per project):
// GET    api/selections.php              → every selection, by name: [{id, name, sensors, filters, created, updated}]
//                                           (filters: {sensor: filter file name}, for the sensors that have one)
// POST   api/selections.php              → create {name, sensors, filters?} → 201 the selection; 409 if the name is taken
// PATCH  api/selections.php?id=          → rename and/or replace the sensors and filters {name?, sensors?, filters?}
// DELETE api/selections.php?id=          → delete

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;
use BertaWeb\Selections;

handle([
    'GET' => fn (App $app) => array_map([Selections::class, 'encodable'], $app->selections->all()),
    'POST' => function (App $app): array {
        $body = jsonBody();
        return ['status' => 201, 'body' => Selections::encodable($app->selections->create(
            stringField($body, 'name') ?? throw new InvalidRequest('Missing name'),
            $body['sensors'] ?? [],
            $body['filters'] ?? []
        ))];
    },
    'PATCH' => function (App $app): array {
        $body = jsonBody();
        return Selections::encodable($app->selections->update(param('id'), stringField($body, 'name'),
            $body['sensors'] ?? null, $body['filters'] ?? null));
    },
    'DELETE' => function (App $app): array {
        $app->selections->get(param('id')); // 404 if there is none
        $app->selections->delete(param('id'));
        return ['deleted' => param('id')];
    },
]);
