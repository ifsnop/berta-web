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

    public function tmp(): string
    {
        return $this->dir($this->data() . '/tmp');
    }

    private function dir(string $path): string
    {
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new \RuntimeException("Cannot create directory $path");
        }
        return $path;
    }
}
