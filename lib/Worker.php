<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Runs queued jobs one at a time (ARCHITECTURE §5). Progress comes only from BERTA's stdout markers; the log
 * (stderr) goes to log.txt and is never parsed, except to show its E> lines when a job fails. log.txt starts with
 * the BERTA command the job ran ("berta-web>").
 *
 * A worker runs for days, and PHP keeps the code it started with: after an update a worker not restarted built
 * BERTA's command with the old code (no -F: coverage filters silently left out). So between jobs the worker checks
 * berta-web's code and, if it changed, loop() returns true and bin/berta-worker.php starts it again.
 */
final class Worker
{
    /** Seconds between a SIGTERM and a SIGKILL when stopping BERTA. */
    private const KILL_AFTER_S = 10;
    /** Most frequent status write while a job runs. */
    private const STATUS_EVERY_S = 1.0;

    private bool $stopping = false;
    /** @var callable(string): void */
    private $log;

    public function __construct(
        private readonly Paths $paths,
        private readonly Queue $queue,
        private readonly Berta $berta,
        ?callable $log = null,
    ) {
        $this->log = $log ?? static function (string $message): void {
            fwrite(STDERR, gmdate('Y-m-d H:i:s') . " $message\n");
        };
    }

    /** Asks the worker to stop: the running job is stopped as if it were cancelled. */
    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * @param bool $untilEmpty return when the queue is empty instead of waiting for more jobs
     * @return bool true if berta-web's code changed: the caller starts the worker again
     */
    public function loop(bool $untilEmpty = false): bool
    {
        $this->recover();
        $code = self::codeVersion();
        while (!$this->stopping) {
            if (self::codeVersion() !== $code) {
                ($this->log)('berta-web changed: starting the worker again');
                return true;
            }
            $id = $this->queue->claim();
            if (null === $id) {
                if ($untilEmpty) {
                    return false;
                }
                $this->sleep(1.0);
                continue;
            }
            $this->runJob($id);
        }
        return false;
    }

    /**
     * A fingerprint of the PHP code the worker runs (lib/ and bin/; BERTA runs as a new process for each job): file
     * names, sizes and modification times, so it is cheap to read every second.
     */
    public static function codeVersion(): string
    {
        $root = Config::root();
        $parts = [];
        foreach (array_merge(glob("$root/lib/*.php") ?: [], glob("$root/bin/*.php") ?: []) as $file) {
            clearstatcache(true, $file);
            $parts[] = $file . ':' . @filesize($file) . ':' . @filemtime($file);
        }
        return sha1(implode("\n", $parts));
    }

    /**
     * Jobs left in running/ by a worker that is gone (killed, machine restarted) are marked failed
     * ("interrupted"), and their BERTA, if still alive, is stopped. Jobs of other live workers are left alone.
     */
    public function recover(): void
    {
        foreach ($this->queue->runningIds() as $id) {
            $status = $this->queue->status($id) ?? [];
            $worker = (int) ($status['worker_pid'] ?? 0);
            if ($worker > 0 && $worker !== getmypid() && self::alive($worker)) {
                continue;
            }
            $pid = (int) ($status['pid'] ?? 0);
            if ($pid > 0 && self::alive($pid)) {
                posix_kill(-$pid, SIGTERM);
            }
            $this->queue->updateStatus($id, ['state' => Queue::FAILED, 'error' => 'interrupted', 'running' => [],
                'finished' => self::now(), 'eta_s' => null]);
            $this->queue->releaseRunning($id);
            ($this->log)("job $id: interrupted (its worker is gone)");
        }
    }

    public function runJob(string $id): void
    {
        $jobDir = $this->paths->job($id);
        $job = $this->queue->job($id);
        if (null === $job) {
            $this->queue->releaseRunning($id);
            return;
        }
        if ($this->queue->isCancelRequested($id)) {
            $this->finish($id, Queue::CANCELLED, null);
            return;
        }

        $args = $this->berta->calculationArgs($job, $jobDir, $this->paths->cache());
        // What was run, at the top of the log: whether the filters (-F) and options went in can always be seen.
        file_put_contents($jobDir . '/log.txt', (new \DateTimeImmutable())->format('Y-m-d H:i:s.v') . ' berta-web> '
            . implode(' ', array_map('escapeshellarg', $args)) . "\n", FILE_APPEND);
        $process = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'],
            2 => ['file', $jobDir . '/log.txt', 'a']], $pipes, $jobDir);
        if (!is_resource($process)) {
            $this->finish($id, Queue::FAILED, 'BERTA could not be started');
            return;
        }
        $pid = (int) proc_get_status($process)['pid'];
        $started = microtime(true);
        $status = $this->queue->updateStatus($id, ['state' => Queue::RUNNING, 'started' => self::now(),
            'pid' => $pid, 'worker_pid' => getmypid(), 'done' => [], 'running' => []]);
        ($this->log)("job $id: started, BERTA pid $pid");

        stream_set_blocking($pipes[1], false);
        $buffer = '';
        $dirty = false;
        $lastWrite = 0.0;
        $termSentAt = null;
        $exitCode = null;

        while (true) {
            $read = [$pipes[1]];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 500000) > 0) {
                $chunk = fread($pipes[1], 65536);
                if (is_string($chunk) && '' !== $chunk) {
                    $buffer .= $chunk;
                    while (false !== ($newline = strpos($buffer, "\n"))) {
                        $dirty = self::applyMarker(substr($buffer, 0, $newline), $status) || $dirty;
                        $buffer = substr($buffer, $newline + 1);
                    }
                }
            }

            $processStatus = proc_get_status($process);
            if (!$processStatus['running']) {
                // exitcode is only reported by the first proc_get_status() after the process ends.
                $exitCode = $processStatus['exitcode'];
                break;
            }

            if (null === $termSentAt && ($this->stopping || $this->queue->isCancelRequested($id))) {
                posix_kill(-$pid, SIGTERM);
                $termSentAt = microtime(true);
                ($this->log)("job $id: stopping BERTA");
            } elseif (null !== $termSentAt && microtime(true) - $termSentAt > self::KILL_AFTER_S) {
                posix_kill(-$pid, SIGKILL);
            }

            if ($dirty && microtime(true) - $lastWrite >= self::STATUS_EVERY_S) {
                $status['eta_s'] = self::eta($status, microtime(true) - $started);
                $status = $this->queue->updateStatus($id, $status);
                $lastWrite = microtime(true);
                $dirty = false;
            }
        }
        // Markers still in the pipe after BERTA ended.
        $buffer .= (string) stream_get_contents($pipes[1]);
        foreach (explode("\n", $buffer) as $line) {
            self::applyMarker($line, $status);
        }
        fclose($pipes[1]);
        $closeCode = proc_close($process);
        $exitCode = (null === $exitCode || -1 === $exitCode) ? $closeCode : $exitCode;
        $this->queue->updateStatus($id, $status);

        if ($this->queue->isCancelRequested($id) || $this->stopping) {
            $this->finish($id, Queue::CANCELLED, $this->stopping ? 'worker stopped' : null);
        } elseif (0 === $exitCode) {
            $this->finish($id, Queue::FINISHED, null);
        } else {
            $log = (string) @file_get_contents($jobDir . '/log.txt');
            $this->finish($id, Queue::FAILED, Berta::jobError($log) ?? "BERTA ended with code $exitCode");
        }
    }

    /**
     * Applies one stdout line to the status. Only BERTA's progress markers are read.
     *
     * @param array<string, mixed> $status
     * @return bool whether the status changed
     */
    public static function applyMarker(string $line, array &$status): bool
    {
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        switch ($parts[0] ?? '') {
            case 'BERTA-NIVELES':
                $status['levels'] = (int) ($parts[1] ?? 0);
                $status['processes'] = (int) ($parts[2] ?? 0);
                return true;
            case 'BERTA-TRABAJANDO':
                if (!isset($parts[1])) {
                    return false;
                }
                $level = (int) $parts[1];
                $status['running'][$level] ??= ['sensor' => null, 'sensors' => 0, 'multi' => null, 'since' => time()];
                if (isset($parts[2])) {
                    $status['running'][$level]['sensor'] = $parts[2];
                    $status['running'][$level]['sensors']++;
                }
                return true;
            case 'BERTA-MULTI':
                // Progress of combining the radars, after the level's last sensor.
                $level = (int) ($parts[1] ?? -1);
                if (!isset($parts[3], $status['running'][$level]) || (int) $parts[3] < 1) {
                    return false;
                }
                $status['running'][$level]['multi'] = ['step' => (int) $parts[2], 'steps' => (int) $parts[3]];
                return true;
            case 'BERTA-NIVEL-TERMINADO':
                if (!isset($parts[1])) {
                    return false;
                }
                $level = (int) $parts[1];
                unset($status['running'][$level]);
                if (!in_array($level, $status['done'], true)) {
                    $status['done'][] = $level;
                    sort($status['done']);
                    $status['last_done'] = time();
                }
                return true;
        }
        return false;
    }

    /** @param array<string, mixed> $status */
    private static function eta(array $status, float $elapsed): ?int
    {
        $done = count($status['done']);
        $levels = (int) ($status['levels'] ?? 0);
        if (0 === $done || $levels <= $done) {
            return 0 === $done ? null : 0;
        }
        return (int) round($elapsed / $done * ($levels - $done));
    }

    private function finish(string $id, string $state, ?string $error): void
    {
        $kmz = Queue::FINISHED === $state ? Files::listFiles($this->paths->job($id) . '/output', 'kmz') : [];
        $this->queue->updateStatus($id, ['state' => $state, 'error' => $error, 'finished' => self::now(),
            'running' => [], 'eta_s' => null, 'kmz' => $kmz]);
        $this->queue->releaseRunning($id);
        ($this->log)("job $id: $state" . (null === $error ? '' : " ($error)"));
    }

    private function sleep(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (!$this->stopping && microtime(true) < $until) {
            usleep(100000);
        }
    }

    private static function alive(int $pid): bool
    {
        return posix_kill($pid, 0) || posix_get_last_error() === 1; // EPERM: alive, owned by someone else
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
