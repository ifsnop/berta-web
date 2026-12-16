<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Daily cleanup (PLAN phase 5): ended jobs past retention_days, BERTA's cache above cache_max_gb, and temporary
 * leftovers (unsent ZIPs, upload staging, half-built jobs and projects) older than a day. The SASSC directory is
 * never touched; neither are queued or running jobs.
 */
final class Cleanup
{
    /** The cache is trimmed to this share of cache_max_gb, so it is not trimmed again by a few bytes every day. */
    public const CACHE_TARGET = 0.9;
    public const TMP_MAX_AGE_S = 86400;

    public function __construct(
        private readonly Config $config,
        private readonly Paths $paths,
        private readonly Queue $queue,
    ) {
    }

    /**
     * @param int $now Unix time (tests pass their own)
     * @param bool $dryRun count what would go, delete nothing
     * @return array{jobs: list<string>, cache_files: int, cache_bytes_freed: int, cache_bytes: int, tmp: list<string>}
     */
    public function run(int $now, bool $dryRun = false): array
    {
        return ['jobs' => $this->jobs($now, $dryRun)] + $this->cache($dryRun) + ['tmp' => $this->leftovers($now, $dryRun)];
    }

    /** @return list<string> ids of the jobs deleted */
    private function jobs(int $now, bool $dryRun): array
    {
        $days = $this->config->int('retention_days');
        if ($days <= 0) {
            return [];
        }
        $deleted = [];
        foreach ($this->queue->all() as ['job' => $job, 'status' => $status]) {
            if (!in_array($status['state'] ?? null, Queue::FINAL_STATES, true)) {
                continue;
            }
            $ended = strtotime((string) ($status['finished'] ?? $job['created'] ?? '')) ?: null;
            if (null === $ended || $now - $ended < $days * 86400) {
                continue;
            }
            if (!$dryRun) {
                try {
                    $this->queue->delete($job['id']);
                } catch (InvalidRequest) {
                    continue; // relaunched or still marked: leave it
                }
            }
            $deleted[] = $job['id'];
        }
        sort($deleted);
        return $deleted;
    }

    /**
     * Deletes the least recently used cache files (latest of access and modification time) until the cache is under
     * CACHE_TARGET of its maximum. Deleting a cache file only costs recomputing it (BERTA-INTERFACE §6).
     *
     * @return array{cache_files: int, cache_bytes_freed: int, cache_bytes: int}
     */
    private function cache(bool $dryRun): array
    {
        $max = (int) round($this->config->float('cache_max_gb') * 1024 ** 3);
        $files = [];
        $total = 0;
        $dir = $this->paths->cache();
        if (is_dir($dir)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && !$file->isLink()) {
                    $files[] = [$file->getPathname(), $file->getSize(), max($file->getATime(), $file->getMTime())];
                    $total += $file->getSize();
                }
            }
        }
        $count = 0;
        $freed = 0;
        if ($max > 0 && $total > $max) {
            usort($files, static fn (array $a, array $b): int => $a[2] <=> $b[2] ?: strcmp($a[0], $b[0]));
            $target = (int) ($max * self::CACHE_TARGET);
            foreach ($files as [$path, $size]) {
                if ($total - $freed <= $target) {
                    break;
                }
                if ($dryRun || @unlink($path)) {
                    $freed += $size;
                    $count++;
                }
            }
            if (!$dryRun) {
                self::removeEmptyDirs($dir);
            }
        }
        return ['cache_files' => $count, 'cache_bytes_freed' => $freed, 'cache_bytes' => $total - $freed];
    }

    /** @return list<string> paths removed, relative to data/ */
    private function leftovers(int $now, bool $dryRun): array
    {
        $candidates = [];
        foreach (scandir($this->paths->tmp()) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                $candidates[] = $this->paths->tmp() . "/$entry";
            }
        }
        foreach ([$this->paths->jobs(), $this->paths->projects()] as $dir) {
            foreach (glob("$dir/.tmp-*") ?: [] as $path) {
                $candidates[] = $path;
            }
        }
        $removed = [];
        foreach ($candidates as $path) {
            $mtime = @lstat($path)['mtime'] ?? $now;
            if ($now - $mtime < self::TMP_MAX_AGE_S) {
                continue;
            }
            if (!$dryRun) {
                Files::deleteTree($path);
            }
            $removed[] = substr($path, strlen($this->paths->data()) + 1);
        }
        sort($removed);
        return $removed;
    }

    private static function removeEmptyDirs(string $root): void
    {
        $dirs = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($dirs as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname()); // fails, as it should, when not empty
            }
        }
    }
}
