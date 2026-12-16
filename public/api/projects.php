<?php
// GET    api/projects.php                       → SASSC (read-only) and every project
// POST   api/projects.php                       → create {name, description} → 201
// POST   api/projects.php?p=&action=reset       → delete every sensor of the project (back to SASSC)
// PATCH  api/projects.php?p=                    → rename and/or change the description {name?, description?}
// DELETE api/projects.php?p=                    → delete the project (its jobs are not affected)

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;

handle([
    'GET' => fn (App $app) => array_merge(
        [['name' => 'SASSC', 'description' => 'Datos de SASSC (solo lectura)', 'readonly' => true]],
        array_map(fn (array $p) => $p + ['readonly' => false], $app->projects->all())
    ),
    'POST' => function (App $app): array {
        if (isset($_GET['p'])) {
            if ('reset' !== ($_GET['action'] ?? null)) {
                throw new InvalidRequest("Unknown action: use action=reset");
            }
            $app->projects->reset(param('p'));
            return $app->projects->meta(param('p'));
        }
        $body = jsonBody();
        return ['status' => 201, 'body' => $app->projects->create(
            stringField($body, 'name') ?? throw new InvalidRequest('Missing name'),
            stringField($body, 'description') ?? ''
        )];
    },
    'PATCH' => function (App $app): array {
        $body = jsonBody();
        return $app->projects->update(param('p'), stringField($body, 'name'), stringField($body, 'description'));
    },
    'DELETE' => function (App $app): array {
        $app->projects->delete(param('p'));
        return ['deleted' => param('p')];
    },
]);
