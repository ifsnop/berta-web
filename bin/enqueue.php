<?php
// Queues a job from the command line and follows its progress until it ends.
//
//   php bin/enqueue.php -r "barajas paracuellos1" -s 100,140,20 -2 [-1] [-c] [--legend] [--no-level-first] [-F "x.filter-sur y.filter"]
//       [-g level|sensor] [-p SASSC] [--no-wait]
//
// If the same calculation is already done (or queued, or running) and nothing has changed, that job is used.
// Exit code: 0 if the job finished, 1 otherwise (or with --no-wait, 0 once it is queued).

declare(strict_types=1);

require dirname(__DIR__) . '/lib/autoload.php';

use BertaWeb\App;
use BertaWeb\InvalidRequest;
use BertaWeb\Queue;

$options = getopt('r:s:12cg:p:F:h', ['no-wait', 'legend', 'no-level-first', 'help']);
if (isset($options['h']) || isset($options['help']) || !isset($options['r'])) {
    fwrite(STDERR, "Usage: php bin/enqueue.php -r \"s1 s2\" [-s min,max,step] [-1] [-2] [-c] [--legend] [--no-level-first] [-F \"filters\"] [-g level|sensor] [-p project] [--no-wait]\n");
    exit(isset($options['r']) ? 0 : 2);
}

$app = App::fromConfig();
$request = [
    'project' => $options['p'] ?? 'SASSC',
    'sensors' => array_values(array_filter(preg_split('/\s+/', trim((string) $options['r'])) ?: [])),
    'steps' => $options['s'] ?? $app->config->string('default_steps'),
    'mono' => isset($options['1']),
    'multi' => isset($options['2']),
    'cone' => isset($options['c']),
    'no_legend' => !isset($options['legend']),
    'level_first' => !isset($options['no-level-first']), // KML names start with the level unless asked otherwise
    // -F: filter file names, each <sensor>.filter or <sensor>.filter-<name>
    'filters' => array_column(array_map(
        static fn (string $f): array => [preg_replace('/\.filter(-[A-Za-z0-9_-]+)?$/D', '', $f), $f],
        preg_split('/\s+/', trim((string) ($options['F'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: []
    ), 1, 0),
    'grouping' => $options['g'] ?? $app->config->string('default_grouping'),
];

try {
    ['id' => $id, 'reused' => $reused] = $app->queue->enqueueOnce($request);
} catch (InvalidRequest $e) {
    fwrite(STDERR, 'Rejected: ' . $e->getMessage() . "\n");
    exit(1);
}
echo $reused ? "nothing has changed, using job $id\n" : "queued $id\n";
if (isset($options['no-wait'])) {
    exit(0);
}

$last = '';
while (true) {
    $status = $app->queue->status($id) ?? [];
    $state = $status['state'] ?? '?';
    $line = $state;
    if (null !== ($status['levels'] ?? null)) {
        $line .= sprintf(' %d/%d', count($status['done']), $status['levels']);
        if ($status['running']) {
            $running = [];
            foreach ($status['running'] as $level => $progress) {
                $running[] = 'FL' . str_pad((string) $level, 3, '0', STR_PAD_LEFT) . (null === $progress['sensor'] ? '' : " {$progress['sensor']}");
            }
            $line .= ' [' . implode(', ', $running) . ']';
        }
        if (null !== ($status['eta_s'] ?? null)) {
            $line .= " ~{$status['eta_s']} s left";
        }
    }
    if ($line !== $last) {
        echo $line, "\n";
        $last = $line;
    }
    if (in_array($state, Queue::FINAL_STATES, true)) {
        if (null !== ($status['error'] ?? null)) {
            echo "error: {$status['error']}\n";
        }
        foreach ($status['kmz'] ?? [] as $file) {
            echo "  {$file['path']} ({$file['size']} bytes)\n";
        }
        exit(Queue::FINISHED === $state ? 0 : 1);
    }
    usleep(500000);
}
