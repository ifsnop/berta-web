<?php
// Saved sensor selections, global (not per project):
// GET    api/selections.php              → every selection, by name: [{id, name, sensors, created, updated}]
// POST   api/selections.php              → create {name, sensors} → 201 the selection; 409 if the name is taken
// PATCH  api/selections.php?id=          → rename and/or replace the sensors {name?, sensors?} → the selection
// DELETE api/selections.php?id=          → delete

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;

handle([
    'GET' => fn (App $app) => $app->selections->all(),
    'POST' => function (App $app): array {
        $body = jsonBody();
        return ['status' => 201, 'body' => $app->selections->create(
            stringField($body, 'name') ?? throw new InvalidRequest('Missing name'),
            $body['sensors'] ?? []
        )];
    },
    'PATCH' => function (App $app): array {
        $body = jsonBody();
        return $app->selections->update(param('id'), stringField($body, 'name'), $body['sensors'] ?? null);
    },
    'DELETE' => function (App $app): array {
        $app->selections->get(param('id')); // 404 if there is none
        $app->selections->delete(param('id'));
        return ['deleted' => param('id')];
    },
]);
