<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Runs BERTA as a program (BERTA-INTERFACE.md). Always proc_open with an argument array, never a shell,
 * and always absolute paths.
 */
final class Berta
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Sensors of a radar directory (-l --json). An empty directory gives [].
     *
     * @return list<array<string, mixed>>
     */
    public function listSensors(string $dir): array
    {
        [$code, $stdout, $stderr] = $this->run(['-l', '--json', '-d', $dir], ['BERTA_JIT' => '0']);
        if (0 !== $code) {
            throw new BertaError(self::lastError($stderr) ?? "BERTA could not list $dir (exit $code)");
        }
        $sensors = json_decode($stdout, true);
        if (!is_array($sensors) || !array_is_list($sensors)) {
            throw new BertaError("BERTA did not list $dir as JSON: " . self::firstLine($stdout));
        }
        return $sensors;
    }

    /**
     * Validates a v2 screening and writes <name>.rdb and <name>.scr into $targetDir (-k --rdb-dir --json).
     * Nothing is written if the screening is not valid.
     *
     * @return array<string, mixed>
     */
    public function importScreening(string $screening, string $targetDir): array
    {
        [$code, $stdout, $stderr] = $this->run(
            ['-k', $screening, '--rdb-dir', $targetDir, '--json'],
            ['BERTA_JIT' => '0']
        );
        if (0 !== $code) {
            throw new BertaError(self::lastError($stderr) ?? "BERTA rejected the screening (exit $code)");
        }
        $sensor = json_decode($stdout, true);
        if (!is_array($sensor) || !isset($sensor['nombre'])) {
            throw new BertaError('BERTA did not describe the screening as JSON: ' . self::firstLine($stdout));
        }
        return $sensor;
    }

    /**
     * The full command line of a job's calculation: run in its own process group (setsid), so that
     * proc_get_status()'s PID is also the group's.
     *
     * @param array<string, mixed> $job job.json
     * @return list<string>
     */
    public function calculationArgs(array $job, string $jobDir, string $cacheDir): array
    {
        $steps = $job['steps'];
        $args = ['setsid', $this->config->string('php'), $this->config->string('berta'),
            '-r', implode(' ', $job['sensors']),
            '-s', $steps['min'] === $steps['max'] ? (string) $steps['min'] : "{$steps['min']},{$steps['max']},{$steps['step']}",
        ];
        if ($job['mono']) {
            $args[] = '-1';
        }
        if ($job['multi']) {
            $args[] = '-2';
        }
        if ($job['cone']) {
            $args[] = '-c';
        }
        if (!empty($job['filters'])) { // never an empty -F: BERTA rejects it
            array_push($args, '-F', implode(' ', $job['filters']));
        }
        if ($job['level_first'] ?? false) { // KML names start with the level; jobs queued before the option ran without it
            $args[] = '--level-first';
        }
        if ($job['no_legend'] ?? false) { // jobs queued by earlier versions do not say: with legend, as they were asked for
            $args[] = '--no-legend';
        }
        array_push($args,
            '--mono-layout', $job['grouping'],
            '-j', 'auto',
            '-d', $jobDir . '/input',
            '-O', $jobDir . '/output',
            '--cache-dir', $cacheDir,
            '--progress'
        );
        return $args;
    }

    /**
     * Runs BERTA to completion.
     *
     * @param list<string> $args BERTA's options
     * @param array<string, string> $env added to the current environment
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    public function run(array $args, array $env = [], ?string $cwd = null): array
    {
        $command = array_merge([$this->config->string('php'), $this->config->string('berta')], $args);
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, $cwd, array_merge(getenv(), $env));
        if (!is_resource($process)) {
            throw new BertaError('Cannot start BERTA');
        }
        // Read both pipes together, so that a full stderr never blocks BERTA while we wait on stdout.
        $out = ['', ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ($open) {
            $read = array_values($open);
            $write = $except = null;
            if (false === stream_select($read, $write, $except, 5)) {
                break;
            }
            foreach ($read as $pipe) {
                $index = array_search($pipe, $open, true);
                $chunk = fread($pipe, 65536);
                if (false === $chunk || ('' === $chunk && feof($pipe))) {
                    fclose($pipe);
                    unset($open[$index]);
                    continue;
                }
                $out[$index - 1] .= $chunk;
            }
        }
        $code = proc_close($process);
        return [$code, $out[0], $out[1]];
    }

    /**
     * Changes when BERTA's own code or its libraries do. From the files and not from its version number, which stays
     * the same over many commits.
     */
    public function codeFingerprint(): string
    {
        $dir = dirname($this->config->string('berta'));
        $hashes = [];
        foreach ([...(glob("$dir/*.php") ?: []), "$dir/composer.lock"] as $file) {
            $hashes[basename($file)] = is_file($file) ? sha1_file($file) : null;
        }
        return sha1(json_encode($hashes, JSON_THROW_ON_ERROR));
    }

    /** The text of the last "E>" line of a BERTA log, or null if there is none. */
    public static function lastError(string $log): ?string
    {
        $last = null;
        foreach (preg_split('/\R/', $log) ?: [] as $line) {
            if (preg_match('/\bE> (.*)$/u', $line, $m)) {
                $last = trim($m[1]);
            }
        }
        return $last;
    }

    /**
     * Why a calculation failed, from its log, or null if it has no "E>" line. With -j the last lines only list the
     * unfinished levels: the cause is the last error of the processes ("[k/n]") before the coordinator's first one,
     * which says what process ended and, if the system killed it, why. Earlier errors may not have stopped anything.
     */
    public static function jobError(string $log): ?string
    {
        $process = $coordinator = null;
        foreach (preg_split('/\R/', $log) ?: [] as $line) {
            if (!preg_match('/^\S+ \S+ (\[\d+\/\d+\] )?E> (.*)$/u', $line, $m)) {
                continue;
            }
            if ('' === $m[1]) {
                $coordinator = trim($m[2]);
                break;
            }
            $process = trim($m[2]);
        }
        if (!preg_match('/^\S+ \S+ \[\d+\/\d+\] /m', $log)) {
            return self::lastError($log); // without -j there is a single process
        }
        return implode('. ', array_filter([$process, $coordinator])) ?: null;
    }

    private static function firstLine(string $text): string
    {
        $line = trim(strtok($text, "\n") ?: '');
        return '' === $line ? '(empty)' : mb_substr($line, 0, 200);
    }
}
