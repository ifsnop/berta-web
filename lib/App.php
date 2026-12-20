<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Wires the objects together from the configuration.
 */
final class App
{
    public readonly Paths $paths;
    public readonly Berta $berta;
    public readonly Sensors $sensors;
    public readonly Queue $queue;
    public readonly Projects $projects;
    public readonly Cleanup $cleanup;
    public readonly Selections $selections;

    public function __construct(public readonly Config $config)
    {
        $this->paths = new Paths($config);
        $this->berta = new Berta($config);
        $this->sensors = new Sensors($config, $this->berta, $this->paths);
        $this->queue = new Queue($config, $this->paths, $this->sensors, $this->berta);
        $this->projects = new Projects($this->paths, $this->sensors, $this->berta);
        $this->cleanup = new Cleanup($config, $this->paths, $this->queue);
        $this->selections = new Selections($this->paths);
    }

    public static function fromConfig(?string $file = null): self
    {
        return new self(Config::load($file));
    }
}
