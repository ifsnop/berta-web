<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * File helpers. Every write under data/ goes through writeAtomic(): a temporary file in the same directory,
 * then rename(), so readers never see a half-written file.
 */
final class Files
{
    public static function writeAtomic(string $path, string $content): void
    {
        $dir = dirname($path);
        $tmp = $dir . '/.' . basename($path) . '.tmp-' . bin2hex(random_bytes(4));
        if (false === @file_put_contents($tmp, $content)) {
            throw new \RuntimeException("Cannot write $tmp");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot rename $tmp to $path");
        }
    }

    /** @return array<mixed>|null null if the file does not exist */
    public static function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $content = @file_get_contents($path);
        if (false === $content) {
            throw new \RuntimeException("Cannot read $path");
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new \RuntimeException("Invalid JSON in $path");
        }
        return $data;
    }

    public static function writeJson(string $path, mixed $data): void
    {
        self::writeAtomic($path, self::json($data) . "\n");
    }

    public static function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Deletes a directory tree. Symbolic links are removed, never followed: a job's snapshot links to the
     * read-only SASSC files.
     */
    public static function deleteTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path) && (is_link($path) || file_exists($path))) {
                throw new \RuntimeException("Cannot delete $path");
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                self::deleteTree($path . '/' . $entry);
            }
        }
        if (!@rmdir($path) && is_dir($path)) {
            throw new \RuntimeException("Cannot delete $path");
        }
    }

    /**
     * Job id: UTC date, time and microseconds, plus 4 random hex digits. Sorting by name is FIFO, also for jobs
     * queued in the same second; within one process the ids always increase.
     */
    public static function jobId(): string
    {
        static $last = 0;
        [$fraction, $seconds] = explode(' ', microtime());
        $micros = (int) $seconds * 1000000 + (int) floor((float) $fraction * 1e6);
        $micros = $last = max($micros, $last + 1);
        return gmdate('Ymd-His', intdiv($micros, 1000000)) . sprintf('-%06d-', $micros % 1000000)
            . bin2hex(random_bytes(2));
    }

    /**
     * Files under $dir with the given extension, as paths relative to $dir with their size, sorted.
     *
     * @return list<array{path: string, size: int}>
     */
    public static function listFiles(string $dir, string $extension): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && strtolower($file->getExtension()) === $extension) {
                $files[] = ['path' => substr($file->getPathname(), strlen($dir) + 1), 'size' => $file->getSize()];
            }
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $files;
    }
}
