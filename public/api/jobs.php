<?php
// GET    api/jobs.php        → every job (request and status), newest first
// POST   api/jobs.php        → queue {project, sensors[], steps{min,max,step}, mono, multi, cone, no_legend,
//                              level_first, grouping, filters?} (no_legend and level_first: true if missing) → 201 {id,
//                              reused: false, state, created}; or 200 with reused: true and the job that already has
//                              that result (or is queued or running), if nothing it depends on has changed
// GET    api/jobs.php?id=&log=1 → {log, truncated}: BERTA's stderr for the job (its last MB if longer)
// DELETE api/jobs.php?id=    → cancel a queued or running job, or delete an ended one

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use BertaWeb\App;
use BertaWeb\Queue;

handle([
    'GET' => fn (App $app) => isset($_GET['log']) ? $app->queue->log(param('id')) : $app->queue->all(),
    'POST' => function (App $app): array {
        $job = $app->queue->enqueueOnce(jsonBody());
        return ['status' => $job['reused'] ? 200 : 201, 'body' => $job];
    },
    'DELETE' => function (App $app): array {
        $id = param('id');
        $status = $app->queue->status(BertaWeb\Names::validateJobId($id));
        if (null !== $status && in_array($status['state'] ?? null, Queue::FINAL_STATES, true)) {
            $app->queue->delete($id);
            return ['deleted' => $id];
        }
        $app->queue->cancel($id);
        return ['cancelled' => $id];
    },
]);
