<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Loads config.php (or the file named by BERTA_WEB_CONFIG) and resolves every path to an absolute one.
 */
final class Config
{
    /** Keys whose values are paths. */
    private const PATHS = ['berta', 'sassc', 'data'];

    private const DEFAULTS = [
        'berta'            => 'berta/main.php',
        'sassc'            => 'berta/spain.tsk',
        'data'             => 'data',
        'php'              => null,
        'default_steps'    => '0,400,10',
        'default_grouping' => 'level',
        'old_job_days'     => 30,
        'cache_max_gb'     => 5,
        'poll_ms'          => 2000,
        'upload_max_mb'    => 50,
    ];

    /** @param array<string, mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    /**
     * @param string|null $file config file; null = BERTA_WEB_CONFIG, else config.php, else config.example.php
     */
    public static function load(?string $file = null): self
    {
        $file ??= getenv('BERTA_WEB_CONFIG') ?: null;
        if (null === $file) {
            $file = self::root() . '/config.php';
            if (!is_file($file)) {
                $file = self::root() . '/config.example.php';
            }
        }
        if (!is_file($file)) {
            throw new \RuntimeException("Configuration file not found: $file");
        }
        $loaded = require $file;
        if (!is_array($loaded)) {
            throw new \RuntimeException("The configuration file must return an array: $file");
        }
        return self::fromArray($loaded);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $values = array_merge(self::DEFAULTS, $values);
        foreach (self::PATHS as $key) {
            $values[$key] = self::absolute((string) $values[$key]);
        }
        if (null === $values['php'] || '' === $values['php']) {
            $values['php'] = self::defaultPhp(PHP_SAPI);
        }
        return new self($values);
    }

    /**
     * The PHP CLI that runs BERTA. Under the CLI it is this PHP; under PHP-FPM, PHP_BINARY is php-fpm itself, so the
     * CLI next to it (PHP_BINDIR/php) is used.
     */
    public static function defaultPhp(string $sapi): string
    {
        return 'cli' === $sapi ? PHP_BINARY : PHP_BINDIR . '/php';
    }

    public static function absolute(string $path): string
    {
        if ('' === $path) {
            throw new \RuntimeException('Empty path in the configuration');
        }
        $path = str_starts_with($path, '/') ? $path : self::root() . '/' . $path;
        return rtrim($path, '/');
    }

    public function get(string $key): mixed
    {
        if (!array_key_exists($key, $this->values)) {
            throw new \RuntimeException("Unknown configuration key: $key");
        }
        return $this->values[$key];
    }

    public function string(string $key): string
    {
        return (string) $this->get($key);
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    public function float(string $key): float
    {
        return (float) $this->get($key);
    }
}
