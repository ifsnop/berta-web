<?php
// Progress of a running job: BERTA's markers into the status, and the times added when the job list is read.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Berta;
use BertaWeb\Queue;
use BertaWeb\Worker;

// 1. Markers.
$status = Queue::initialStatus();
foreach (['BERTA-NIVELES 41 4', 'BERTA-TRABAJANDO 0', 'BERTA-TRABAJANDO 0 alicante', 'BERTA-TRABAJANDO 0 sierraespuna',
    'BERTA-TRABAJANDO 10'] as $line) {
    check(Worker::applyMarker($line, $status), "marker read: $line");
}
eq([4, 'sierraespuna', 2], [$status['processes'], $status['running'][0]['sensor'], $status['running'][0]['sensors']],
    'current sensor and how many have started');
eq([null, 0], [$status['running'][10]['sensor'], $status['running'][10]['sensors']], 'a level with no sensor yet');
check(Worker::applyMarker('BERTA-MULTI 0 3 4', $status), 'marker read: BERTA-MULTI');
eq(['step' => 3, 'steps' => 4], $status['running'][0]['multi'], 'how far the level is in combining the radars');
check(!Worker::applyMarker('BERTA-MULTI 20 3 4', $status) && !isset($status['running'][20]), 'ignored for a level not in progress');
Worker::applyMarker('BERTA-NIVEL-TERMINADO 10', $status);
eq([[10], [0]], [$status['done'], array_keys($status['running'])], 'a finished level is no longer in progress');
check(isset($status['last_done']), 'time of the last finished level');

// 2. Times, with the figures of a real job: 30 levels in 58 s with 4 processes, and FL000 still going.
$start = strtotime('2026-12-20T00:00:00Z');
$level = ['sensor' => 'sierraespuna', 'sensors' => 11, 'since' => $start];
$status = ['state' => Queue::RUNNING, 'levels' => 41, 'processes' => 4, 'done' => range(10, 300, 10),
    'running' => [0 => $level], 'started' => '2026-12-20T00:00:00Z', 'last_done' => $start + 58, 'eta_s' => 21];
$read = Queue::withTimes($status, $start + 300);
eq([300, true, null], [$read['running']->{'0'}['elapsed_s'], $read['running']->{'0'}['slow'], $read['eta_s']],
    'a level far slower than the others: flagged, and no time left');
$read = Queue::withTimes($status, $start + 25);
eq([false, 21], [$read['running']->{'0'}['slow'], $read['eta_s']], 'under 30 s nothing is slow');
$read = Queue::withTimes(['done' => [], 'last_done' => null] + $status, $start + 300);
eq([false, 21], [$read['running']->{'0'}['slow'], $read['eta_s']], 'with no finished level there is nothing to compare with');
$ended = ['state' => Queue::FINISHED, 'running' => []] + $status;
eq($ended, Queue::withTimes($ended, $start + 300), 'a job that is not running is left as it is');

// 3. Why a job failed: the lines BERTA wrote when a process ran out of memory.
$at = '2026-12-20 00:27:11.085 ';
$end = $at . "E> El proceso 1/4 ha terminado con error (código 255), se paran los demás\n" . $at . "E> Niveles sin terminar (2): 0 40\n";
eq('Sin memoria calculando FL000. El proceso 1/4 ha terminado con error (código 255), se paran los demás',
    Berta::jobError($at . "[2/4] E> Contorno abierto\n" . $at . "[1/4] E> Sin memoria calculando FL000\n" . $end),
    'cause and process, not the unfinished levels');
eq('El proceso 1/4 ha muerto por la señal 9', Berta::jobError($at . "[1/4] I> Áreas\n" . $at
    . "E> El proceso 1/4 ha muerto por la señal 9\n" . $at . "E> Niveles sin terminar (1): 0\n"), 'a killed process writes nothing');
eq('Sin memoria', Berta::jobError($at . "E> Contorno abierto\n" . $at . "E> Sin memoria\n"), 'without -j, the last error');
eq(null, Berta::jobError($at . "I> Fin\n"), 'no errors');

finish();
