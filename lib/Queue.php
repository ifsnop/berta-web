<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * The job queue (ARCHITECTURE §5). A job is a directory jobs/<id>/; queue/<id> and running/<id> are empty
 * markers, and claiming a job is an atomic rename() from one to the other, so no locks are needed.
 */
final class Queue
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const FINISHED = 'finished';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const FINAL_STATES = [self::FINISHED, self::FAILED, self::CANCELLED];
    /** A level is slow when it takes longer than this many seconds and this many times the mean of the finished ones. */
    private const SLOW_LEVEL_S = 30;
    private const SLOW_LEVEL_TIMES = 3;

    public const GROUPINGS = ['level', 'sensor'];
    public const MAX_LEVEL = 600;

    public function __construct(
        private readonly Config $config,
        private readonly Paths $paths,
        private readonly Sensors $sensors,
        private readonly Berta $berta,
    ) {
    }

    /**
     * What the interface asks for: queues the request, unless a job with the same fingerprint (same project, options,
     * sensor data and BERTA) is already finished, running or queued. Then nothing is calculated again and that job is
     * the answer. Failed and cancelled jobs do not count.
     *
     * @param array<string, mixed> $request see enqueue()
     * @return array{id: string, reused: bool, state: string, created: string}
     */
    public function enqueueOnce(array $request): array
    {
        $job = $this->validate($request);
        $same = $this->sameJob($job['fingerprint']);
        if (null !== $same) {
            return $same;
        }
        $id = $this->create($job);
        return ['id' => $id, 'reused' => false, 'state' => self::QUEUED, 'created' => (string) $this->job($id)['created']];
    }

    /**
     * Validates a request, creates the job with its input snapshot and puts it in the queue, even if the same
     * calculation is already done (see enqueueOnce()).
     *
     * @param array<string, mixed> $request {project, sensors[], steps{min,max,step}, mono, multi, cone, no_legend
     *     (default true), level_first (default true), grouping, filters{sensor: filter file name}}
     * @return string the job id
     */
    public function enqueue(array $request): string
    {
        return $this->create($this->validate($request));
    }

    /** @param array<string, mixed> $job from validate() */
    private function create(array $job): string
    {
        $id = Files::jobId();
        $job = ['id' => $id, 'created' => gmdate('Y-m-d\TH:i:s\Z')] + $job;

        // Build the whole job in a temporary directory and rename it into place: a job directory is
        // never seen half made.
        $tmp = $this->paths->jobs() . '/.tmp-' . $id;
        try {
            mkdir($tmp . '/input/radar_data.rbk', 0775, true);
            $this->snapshot($job['_sensors'], $job['filters'] ?? [], $tmp . '/input/radar_data.rbk');
            unset($job['_sensors']);
            Files::writeJson($tmp . '/job.json', $job);
            Files::writeJson($tmp . '/status.json', self::initialStatus());
            if (!rename($tmp, $this->paths->job($id))) {
                throw new \RuntimeException("Cannot create job $id");
            }
        } catch (\Throwable $e) {
            Files::deleteTree($tmp);
            throw $e;
        }
        touch($this->paths->queue() . '/' . $id);
        return $id;
    }

    /**
     * The job that already has this fingerprint: a finished one if there is any, else one running or queued (unless
     * it is being cancelled); the newest of each.
     *
     * @return array{id: string, reused: bool, state: string, created: string}|null
     */
    private function sameJob(string $fingerprint): ?array
    {
        $pending = null;
        foreach ($this->all() as ['job' => $job, 'status' => $status]) {
            if (($job['fingerprint'] ?? null) !== $fingerprint) { // jobs queued by earlier versions have none
                continue;
            }
            $same = ['id' => $job['id'], 'reused' => true, 'state' => $status['state'], 'created' => $job['created']];
            if (self::FINISHED === $status['state']) {
                return $same;
            }
            if (in_array($status['state'], [self::QUEUED, self::RUNNING], true) && !$this->isCancelRequested($job['id'])) {
                $pending ??= $same;
            }
        }
        return $pending;
    }

    /** Takes the oldest queued job, or returns null when the queue is empty. */
    public function claim(): ?string
    {
        $queue = $this->paths->queue();
        foreach ($this->markers($queue) as $id) {
            // If rename() fails, another worker took it (or it was cancelled): try the next one.
            if (@rename("$queue/$id", $this->paths->running() . "/$id")) {
                return $id;
            }
        }
        return null;
    }

    /**
     * Every job with its request and status, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $jobs = [];
        foreach (scandir($this->paths->jobs(), SCANDIR_SORT_DESCENDING) ?: [] as $entry) {
            if (1 === preg_match(Names::JOB_ID_PATTERN, $entry) && is_dir($this->paths->jobs() . "/$entry")) {
                $job = $this->job($entry);
                $status = $this->status($entry);
                if (null !== $job && null !== $status) {
                    $jobs[] = ['job' => $job, 'status' => self::withTimes($status, time())];
                }
            }
        }
        return $jobs;
    }

    /** @return array<string, mixed>|null */
    public function job(string $id): ?array
    {
        return Files::readJson($this->paths->job($id) . '/job.json');
    }

    /** @return array<string, mixed>|null */
    public function status(string $id): ?array
    {
        return Files::readJson($this->paths->job($id) . '/status.json');
    }

    /**
     * Merges $changes into status.json. Only one process writes a job's status at a time: the API while
     * the job is queued (it removes the marker first), the worker while it runs.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed> the new status
     */
    public function updateStatus(string $id, array $changes): array
    {
        $status = array_merge($this->status($id) ?? self::initialStatus(), $changes);
        Files::writeJson($this->paths->job($id) . '/status.json', self::encodable($status));
        return $status;
    }

    /**
     * Cancels a job: a queued one is taken out of the queue and marked cancelled; for a running one, the
     * worker sees the cancel file and stops BERTA.
     */
    public function cancel(string $id): void
    {
        $this->requireJob($id);
        if (@unlink($this->paths->queue() . "/$id")) {
            $this->updateStatus($id, ['state' => self::CANCELLED, 'finished' => gmdate('Y-m-d\TH:i:s\Z')]);
            return;
        }
        if (is_file($this->paths->running() . "/$id")) {
            touch($this->paths->job($id) . '/cancel');
            return;
        }
        throw new InvalidRequest("Job $id is not queued or running", 409);
    }

    /** Deletes a finished, failed or cancelled job and all its files. */
    public function delete(string $id): void
    {
        $status = $this->requireJob($id);
        if (!in_array($status['state'] ?? null, self::FINAL_STATES, true)
            || is_file($this->paths->queue() . "/$id") || is_file($this->paths->running() . "/$id")) {
            throw new InvalidRequest("Job $id has not ended: cancel it first", 409);
        }
        Files::deleteTree($this->paths->job($id));
    }

    /** Parses "min,max,step" or a single level "100". */
    public static function parseSteps(string $steps): array
    {
        if (1 === preg_match('/^\s*(\d+)\s*$/', $steps, $m)) {
            return ['min' => (int) $m[1], 'max' => (int) $m[1], 'step' => 1];
        }
        if (1 !== preg_match('/^\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*$/', $steps, $m)) {
            throw new InvalidRequest("Invalid steps '$steps': expected min,max,step or a single level");
        }
        return ['min' => (int) $m[1], 'max' => (int) $m[2], 'step' => (int) $m[3]];
    }

    /** @return array<string, mixed> */
    public static function initialStatus(): array
    {
        return ['state' => self::QUEUED, 'levels' => null, 'processes' => null, 'done' => [], 'running' => [],
            'started' => null, 'last_done' => null, 'eta_s' => null, 'finished' => null, 'pid' => null, 'worker_pid' => null,
            'error' => null, 'kmz' => []];
    }

    /**
     * Adds to a running job what depends on the moment it is read: the seconds each level in progress has taken
     * ('elapsed_s') and whether it is far slower than the levels already finished ('slow'). With a slow level the
     * time left cannot be estimated from the finished ones, so 'eta_s' is null.
     *
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    public static function withTimes(array $status, int $now): array
    {
        if (self::RUNNING !== ($status['state'] ?? null)) {
            return $status;
        }
        $done = count($status['done'] ?? []);
        $mean = null; // seconds that one process takes per level, until the last finished level
        if ($done > 0 && isset($status['last_done'], $status['started'])) {
            $mean = ($status['last_done'] - strtotime($status['started'])) * max(1, (int) $status['processes']) / $done;
        }
        foreach ($status['running'] as $level => $running) {
            $elapsed = max(0, $now - $running['since']);
            $slow = null !== $mean && $elapsed > max(self::SLOW_LEVEL_S, self::SLOW_LEVEL_TIMES * $mean);
            $status['running'][$level] += ['elapsed_s' => $elapsed, 'slow' => $slow];
            if ($slow) {
                $status['eta_s'] = null;
            }
        }
        $status['running'] = (object) $status['running'];
        return $status;
    }

    /**
     * JSON-safe status: 'running' is a map from level to its progress and must stay an object even when its keys
     * are 0, 1, 2...
     *
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    public static function encodable(array $status): array
    {
        $status['running'] = (object) ($status['running'] ?? []);
        $status['done'] = array_values($status['done'] ?? []);
        return $status;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed> the job, with its fingerprint, and the chosen sensors' data under '_sensors'
     */
    private function validate(array $request): array
    {
        $project = $request['project'] ?? Sensors::SASSC;
        if (!is_string($project)) {
            throw new InvalidRequest('project must be a string');
        }
        $available = $this->sensors->forProject($project);

        $names = $request['sensors'] ?? null;
        if (!is_array($names) || [] === $names || !array_is_list($names)) {
            throw new InvalidRequest('Choose at least one sensor');
        }
        $chosen = [];
        foreach ($names as $name) {
            if (!is_string($name) || !isset($available[$name])) {
                throw new InvalidRequest('Unknown sensor: ' . (is_string($name) ? "'$name'" : 'not a name'));
            }
            if (!$available[$name]['screening_existe']) {
                throw new InvalidRequest("Sensor '$name' has no screening and cannot be calculated");
            }
            $chosen[$name] = $available[$name];
        }
        if (count($chosen) !== count($names)) {
            throw new InvalidRequest('A sensor was chosen twice');
        }

        $steps = $request['steps'] ?? $this->config->string('default_steps');
        $steps = is_string($steps) ? self::parseSteps($steps) : $steps;
        if (!is_array($steps)) {
            throw new InvalidRequest('steps must be {min, max, step}');
        }
        foreach (['min', 'max', 'step'] as $key) {
            if (!isset($steps[$key]) || !is_int($steps[$key])) {
                throw new InvalidRequest("steps.$key must be an integer");
            }
        }
        if ($steps['min'] < 0 || $steps['min'] > $steps['max'] || $steps['max'] > self::MAX_LEVEL || $steps['step'] < 1) {
            throw new InvalidRequest('Steps must satisfy 0 ≤ min ≤ max ≤ ' . self::MAX_LEVEL . ' and step ≥ 1');
        }

        $flags = [];
        foreach (['mono' => false, 'multi' => false, 'cone' => false, 'no_legend' => true, 'level_first' => true] as $key => $default) {
            $value = $request[$key] ?? $default;
            if (!is_bool($value)) {
                throw new InvalidRequest("$key must be true or false");
            }
            $flags[$key] = $value;
        }
        if (!$flags['mono'] && !$flags['multi']) {
            throw new InvalidRequest('Choose single-radar, multi-radar or both');
        }
        if ($flags['multi'] && count($chosen) < 2) {
            throw new InvalidRequest('Multi-radar needs at least two sensors');
        }

        // At most one filter per sensor, one of its usable filters (BERTA's -F). Left out of the job when there is none.
        $filters = $request['filters'] ?? [];
        if (!is_array($filters) || ([] !== $filters && array_is_list($filters))) {
            throw new InvalidRequest('filters must map sensors to filter names');
        }
        foreach ($filters as $sensor => $filter) {
            if (!isset($chosen[$sensor])) {
                throw new InvalidRequest("A filter for '$sensor', which is not a chosen sensor");
            }
            $usable = array_column(array_filter($chosen[$sensor]['filtros'] ?? [], fn (array $f): bool => null === $f['error']), 'nombre');
            if (!is_string($filter) || !in_array($filter, $usable, true)) {
                throw new InvalidRequest("Sensor '$sensor' has no usable filter " . (is_string($filter) ? "'$filter'" : ''));
            }
        }
        ksort($filters, SORT_STRING);

        $grouping = $request['grouping'] ?? $this->config->string('default_grouping');
        if (!in_array($grouping, self::GROUPINGS, true)) {
            throw new InvalidRequest("grouping must be 'level' or 'sensor'");
        }

        $job = ['project' => $project, 'sensors' => array_keys($chosen),
            'steps' => ['min' => $steps['min'], 'max' => $steps['max'], 'step' => $steps['step']],
            'mono' => $flags['mono'], 'multi' => $flags['multi'], 'cone' => $flags['cone'],
            'no_legend' => $flags['no_legend'], 'level_first' => $flags['level_first'], 'grouping' => $grouping] + ($filters ? ['filters' => $filters] : []);
        return $job + ['fingerprint' => $this->fingerprint($job, $chosen), '_sensors' => $chosen];
    }

    /**
     * Identifies a calculation by everything its result depends on: the request, the content (not the date or path)
     * of every .rdb, screening and chosen filter, and BERTA's code. The order of the sensors does not matter, nor does the grouping
     * without single-radar output or the legend without multi-radar, nor the step
     * of a single level.
     *
     * @param array<string, mixed> $job
     * @param array<string, array<string, mixed>> $sensors
     */
    private function fingerprint(array $job, array $sensors): string
    {
        $hashes = []; // by path: x and x-psr share their files
        $data = [];
        foreach ($sensors as $name => $sensor) {
            $paths = [(string) $sensor['rdb'], (string) $sensor['screening']];
            if (isset($job['filters'][$name])) { // its name is in $job: it is written in the KML
                $paths[] = dirname((string) $sensor['rdb']) . '/' . $job['filters'][$name];
            }
            foreach ($paths as $path) {
                $hashes[$path] ??= @sha1_file($path) ?: throw new \RuntimeException("Cannot read $path");
                $data[$name][] = $hashes[$path];
            }
        }
        ksort($data, SORT_STRING);
        unset($job['sensors']);
        if (!$job['mono']) {
            unset($job['grouping']);
        }
        if (!$job['multi']) {
            unset($job['no_legend']);
        }
        // level_first stays even without multi-radar: it renames single-radar documents too
        if ($job['steps']['min'] === $job['steps']['max']) {
            unset($job['steps']['step']);
        }
        return sha1(json_encode([$job, $data, $this->berta->codeFingerprint()], JSON_THROW_ON_ERROR));
    }

    /**
     * The job's input: one entry per .rdb (x and x-psr share x.rdb). A SASSC .rdb is a symbolic link (BERTA
     * finds its screening next to the real file, or by its absolute path). A project .rdb is copied byte for
     * byte, so the cache fingerprint is unchanged. Its screening is hard-linked when it is the project's own
     * (uploaded, next to the .rdb); a SASSC screening is found by the absolute path the .rdb names, like a SASSC
     * sensor's, and is not copied.
     *
     * Each chosen filter is copied next to its .rdb, also next to a SASSC sensor's link: BERTA looks for filters only
     * in the directory of the .rdb it is given (filters.md §4.4), and the copy cannot change while the job waits.
     *
     * @param array<string, array<string, mixed>> $sensors
     * @param array<string, string> $filters sensor => filter file name
     */
    private function snapshot(array $sensors, array $filters, string $dir): void
    {
        $done = [];
        foreach ($sensors as $name => $sensor) {
            $rdb = (string) $sensor['rdb'];
            if (isset($filters[$name])) { // x and x-psr share their .rdb, and each may have a filter
                if (!copy(dirname($rdb) . '/' . $filters[$name], "$dir/{$filters[$name]}")) {
                    throw new \RuntimeException("Cannot copy the filter {$filters[$name]}");
                }
            }
            $target = $dir . '/' . basename($rdb);
            if (isset($done[$target])) {
                continue;
            }
            $done[$target] = true;
            if ('sassc' === $sensor['origin']) {
                if (!symlink($rdb, $target)) {
                    throw new \RuntimeException("Cannot link $rdb");
                }
                continue;
            }
            if (!copy($rdb, $target)) {
                throw new \RuntimeException("Cannot copy $rdb");
            }
            $screening = (string) $sensor['screening'];
            if (realpath(dirname($screening)) !== realpath(dirname($rdb))) {
                continue; // SASSC's screening, by absolute path
            }
            if (!link($screening, $dir . '/' . basename($screening))) {
                throw new \RuntimeException("Cannot link $screening");
            }
        }
    }

    /** The most of a log api/jobs.php sends: its end, where a failure is. */
    public const LOG_MAX_BYTES = 1048576;

    /**
     * BERTA's stderr for a job (log.txt), or its last LOG_MAX_BYTES, starting at a whole line. Empty before the job
     * starts.
     *
     * @return array{log: string, truncated: bool}
     */
    public function log(string $id): array
    {
        $this->requireJob(Names::validateJobId($id));
        $file = $this->paths->job($id) . '/log.txt';
        $size = (int) @filesize($file);
        if ($size <= self::LOG_MAX_BYTES) {
            return ['log' => (string) @file_get_contents($file), 'truncated' => false];
        }
        $tail = (string) @file_get_contents($file, false, null, $size - self::LOG_MAX_BYTES);
        $newline = strpos($tail, "\n");
        return ['log' => false === $newline ? $tail : substr($tail, $newline + 1), 'truncated' => true];
    }

    /** @return array<string, mixed> */
    private function requireJob(string $id): array
    {
        $status = $this->status($id);
        if (null === $status) {
            throw new InvalidRequest("Job not found: $id", 404);
        }
        return $status;
    }

    /** @return list<string> marker names, oldest first */
    private function markers(string $dir): array
    {
        $ids = array_values(array_filter(
            scandir($dir, SCANDIR_SORT_ASCENDING) ?: [],
            static fn (string $entry): bool => 1 === preg_match(Names::JOB_ID_PATTERN, $entry)
        ));
        return $ids;
    }

    /** @return list<string> ids of the jobs claimed by a worker */
    public function runningIds(): array
    {
        return $this->markers($this->paths->running());
    }

    public function releaseRunning(string $id): void
    {
        @unlink($this->paths->running() . "/$id");
    }

    public function isCancelRequested(string $id): bool
    {
        return is_file($this->paths->job($id) . '/cancel');
    }
}
