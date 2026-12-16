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

    public function __construct(public readonly Config $config)
    {
        $this->paths = new Paths($config);
        $this->berta = new Berta($config);
        $this->sensors = new Sensors($config, $this->berta);
        $this->queue = new Queue($config, $this->paths, $this->sensors);
    }

    public static function fromConfig(?string $file = null): self
    {
        return new self(Config::load($file));
    }
}
