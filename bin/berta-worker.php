<?php
// Runs queued BERTA jobs one at a time. Usage: php bin/berta-worker.php [--until-empty]
//   --until-empty  exit when the queue is empty (for tests and one-off runs)
// SIGTERM or SIGINT stop the running job (as if cancelled) and end the worker.
// When berta-web's code changes (an update), the worker starts itself again between jobs, with the same PID: a worker
// left running with the old code would run jobs the old way (Worker::codeVersion).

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

if ($worker->loop(in_array('--until-empty', $argv, true))) {
    pcntl_exec(PHP_BINARY, array_merge([__FILE__], array_slice($argv, 1)));
    fwrite(STDERR, "Cannot start the worker again: restart it\n");
    exit(1);
}
