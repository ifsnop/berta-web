<?php
// Claims jobs until the queue is empty and prints each claimed id (used by test_queue.php).

declare(strict_types=1);

require dirname(__DIR__, 2) . '/lib/autoload.php';

$app = BertaWeb\App::fromConfig();
while (null !== ($id = $app->queue->claim())) {
    echo $id, "\n";
    usleep(1000);
}
