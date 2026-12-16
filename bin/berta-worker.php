<?php
// Runs queued BERTA jobs one at a time. Usage: php bin/berta-worker.php [--until-empty]
//   --until-empty  exit when the queue is empty (for tests and one-off runs)
// SIGTERM or SIGINT stop the running job (as if cancelled) and end the worker.

declare(strict_types=1);

require dirname(__DIR__) . '/lib/autoload.php';

use BertaWeb\App;
use BertaWeb\Worker;

$app = App::fromConfig();
$worker = new Worker($app->paths, $app->queue, $app->berta);

pcntl_async_signals(true);
foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
    pcntl_signal($signal, static fn () => $worker->stop());
}

$worker->loop(in_array('--until-empty', $argv, true));
