<?php
// Coverage filters of a sensor (BERTA's docs/filters.md). Changes answer with the project's sensor list, as
// api/sensors.php does; a change to a SASSC sensor's filter copies the sensor into the project first.
// GET    api/filters.php?p=&s=&label=    → {name, text}: the file, comments included
// POST   api/filters.php?p=&s=           → add {label, text | sectors} → 201; 409 if it exists; 422 with BERTA's error
// PUT    api/filters.php?p=&s=           → replace {label, text | sectors, old_label?} (old_label: rename it)
// DELETE api/filters.php?p=&s=&label=    → delete
// label: what follows ".filter-", '' for the plain <sensor>.filter. sectors: [[rho_ini, rho_fin, theta_ini,
// theta_fin, fl_ini, fl_fin], …]. SASSC itself is read-only: 409.

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;
use BertaWeb\Projects;

/** The label of a request: in the body for POST and PUT, in the address for GET and DELETE. */
function filterLabel(array $source): string
{
    $label = $source['label'] ?? null;
    if (!is_string($label)) {
        throw new InvalidRequest('Missing label (empty for the plain filter)');
    }
    return $label;
}

/** @return string|list<array<int|string, mixed>> */
function filterContent(array $body): string|array
{
    if (isset($body['text'])) {
        return is_string($body['text']) ? $body['text'] : throw new InvalidRequest('text must be text');
    }
    if (isset($body['sectors']) && is_array($body['sectors']) && array_is_list($body['sectors'])) {
        return $body['sectors'];
    }
    throw new InvalidRequest('Give text or sectors');
}

$save = function (App $app, bool $replace): array {
    $body = jsonBody();
    $oldLabel = $replace && isset($body['old_label']) ? filterLabel(['label' => $body['old_label']]) : null;
    $app->projects->saveFilter(param('p'), param('s'), filterLabel($body), filterContent($body), $replace, $oldLabel);
    return $app->sensors->forApi(param('p'));
};

handle([
    'GET' => fn (App $app) => [
        'name' => Projects::filterName(param('s'), filterLabel($_GET)),
        'text' => $app->projects->filterText((string) ($_GET['p'] ?? 'SASSC'), param('s'), filterLabel($_GET)),
    ],
    'POST' => fn (App $app) => ['status' => 201, 'body' => $save($app, false)],
    'PUT' => fn (App $app) => $save($app, true),
    'DELETE' => function (App $app): array {
        $app->projects->deleteFilter(param('p'), param('s'), filterLabel($_GET));
        return $app->sensors->forApi(param('p'));
    },
]);
