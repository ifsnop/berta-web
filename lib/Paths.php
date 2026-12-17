<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Layout of the data directory (ARCHITECTURE §3). Every directory is created on first use.
 */
final class Paths
{
    public function __construct(private readonly Config $config)
    {
    }

    public function data(): string
    {
        return $this->config->string('data');
    }

    public function projects(): string
    {
        return $this->dir($this->data() . '/projects');
    }

    public function project(string $name): string
    {
        return $this->projects() . '/' . Names::validate($name, 'project');
    }

    public function jobs(): string
    {
        return $this->dir($this->data() . '/jobs');
    }

    public function queue(): string
    {
        return $this->dir($this->jobs() . '/queue');
    }

    public function running(): string
    {
        return $this->dir($this->jobs() . '/running');
    }

    public function job(string $id): string
    {
        return $this->jobs() . '/' . Names::validateJobId($id);
    }

    public function cache(): string
    {
        return $this->dir($this->data() . '/cache');
    }

    public function selections(): string
    {
        return $this->dir($this->data() . '/selections');
    }

    public function tmp(): string
    {
        return $this->dir($this->data() . '/tmp');
    }

    /** A directory berta-web writes to, created if missing; the error says why when it cannot be. */
    private function dir(string $path): string
    {
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new \RuntimeException("Cannot create directory $path: " . $this->whyNotWritable($path));
        }
        if (!is_writable($path)) {
            throw new \RuntimeException("Cannot write to directory $path: " . $this->whyNotWritable($path));
        }
        return $path;
    }

    /**
     * Explains a permission failure: who berta-web runs as and who owns the nearest existing directory. The usual
     * cause is an installation done as root, where data/ ends up owned by root and PHP-FPM cannot write to it.
     */
    private function whyNotWritable(string $path): string
    {
        $existing = $path;
        while (!file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        $owner = self::userName((int) @fileowner($existing)) . ':' . self::groupName((int) @filegroup($existing));
        $mode = sprintf('%o', (int) @fileperms($existing) & 0777);
        $user = self::userName(function_exists('posix_geteuid') ? posix_geteuid() : (int) getmyuid());
        return "berta-web runs as user $user, and $existing belongs to $owner (mode $mode). The web (PHP-FPM) and "
            . "the worker must run as the same user, and that user must own {$this->data()} and everything in it "
            . '(docs/INSTALL.md §2).';
    }

    private static function userName(int $uid): string
    {
        $entry = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
        return is_array($entry) ? $entry['name'] : "uid $uid";
    }

    private static function groupName(int $gid): string
    {
        $entry = function_exists('posix_getgrgid') ? posix_getgrgid($gid) : false;
        return is_array($entry) ? $entry['name'] : "gid $gid";
    }
}
