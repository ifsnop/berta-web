<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Saved sensor selections ("drna centro" = paracuellos1, paracuellos2, alcolea, barajas, madrid). They are global,
 * not per project: a selection names sensors, and each project uses the ones it has. One file per selection,
 * data/selections/<id>.json, written atomically; the id is random, so the name can be any text.
 */
final class Selections
{
    public const MAX_NAME = 60;
    private const ID_PATTERN = '/^[0-9a-f]{12}$/D';

    public function __construct(private readonly Paths $paths)
    {
    }

    /** @return list<array{id: string, name: string, sensors: list<string>, created: string, updated: string}> by name */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->paths->selections() . '/*.json') ?: [] as $file) {
            $selection = Files::readJson($file); // null: deleted meanwhile
            if (null !== $selection) {
                $out[] = $selection;
            }
        }
        usort($out, fn (array $a, array $b): int => strcmp(self::key($a['name']), self::key($b['name'])));
        return $out;
    }

    /** @return array{id: string, name: string, sensors: list<string>, created: string, updated: string} */
    public function get(string $id): array
    {
        return Files::readJson($this->file($id)) ?? throw new InvalidRequest('Selection not found', 404);
    }

    /**
     * The selection that gives exactly these sensors, or null: the one with the same sensors or, failing that, one
     * whose other sensors the project cannot calculate (using it there ticks only these). If several do, the first
     * by name.
     *
     * @param list<string> $sensors
     * @param callable(): ?list<string> $available the sensors the project can calculate, null if it is gone; called only if
     *     needed
     */
    public function forSensors(array $sensors, callable $available): ?array
    {
        $wider = [];
        foreach ($this->all() as $selection) {
            if (array_diff($sensors, $selection['sensors'])) {
                continue;
            }
            if (count($selection['sensors']) === count($sensors)) {
                return $selection;
            }
            $wider[] = $selection;
        }
        $available = $wider ? $available() : null;
        foreach (null === $available ? [] : $wider as $selection) {
            if (!array_intersect(array_diff($selection['sensors'], $sensors), $available)) {
                return $selection;
            }
        }
        return null;
    }

    /** A selection's name as part of a file name: letters (accents too), digits, '.', '-' and '_'; may be empty. */
    public static function fileName(string $name): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}.-]+/u', '_', $name), '_.-');
    }

    /** @param mixed $sensors a list of sensor names */
    public function create(string $name, mixed $sensors = []): array
    {
        $now = self::now();
        $selection = ['id' => bin2hex(random_bytes(6)), 'name' => $this->validName($name), 'sensors' => self::validSensors($sensors),
            'created' => $now, 'updated' => $now];
        Files::writeJson($this->file($selection['id']), $selection);
        return $selection;
    }

    /** Renames a selection and/or replaces its sensors. @param mixed $sensors null: unchanged */
    public function update(string $id, ?string $name, mixed $sensors): array
    {
        $selection = $this->get($id);
        if (null !== $name) {
            $selection['name'] = $this->validName($name, $id);
        }
        if (null !== $sensors) {
            $selection['sensors'] = self::validSensors($sensors);
        }
        $selection['updated'] = self::now();
        Files::writeJson($this->file($id), $selection);
        return $selection;
    }

    public function delete(string $id): void
    {
        $file = $this->file($id);
        if (!@unlink($file) && file_exists($file)) {
            throw new \RuntimeException("Cannot delete $file");
        }
    }

    private function file(string $id): string
    {
        if (1 !== preg_match(self::ID_PATTERN, $id)) {
            throw new InvalidRequest("Invalid selection id: '$id'");
        }
        return $this->paths->selections() . "/$id.json";
    }

    /** Trimmed, inner spaces collapsed, 1–60 characters, no control characters, unique ignoring case. */
    private function validName(string $name, ?string $except = null): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ('' === $name || mb_strlen($name) > self::MAX_NAME || 1 === preg_match('/\p{C}/u', $name)) {
            throw new InvalidRequest('A selection name has 1 to ' . self::MAX_NAME . ' characters');
        }
        foreach ($this->all() as $other) {
            if ($other['id'] !== $except && self::key($other['name']) === self::key($name)) {
                throw new InvalidRequest("A selection called '{$other['name']}' already exists", 409);
            }
        }
        return $name;
    }

    /** @return list<string> sorted, without repeats */
    private static function validSensors(mixed $sensors): array
    {
        if (!is_array($sensors) || !array_is_list($sensors)) {
            throw new InvalidRequest('sensors must be a list of sensor names');
        }
        foreach ($sensors as $sensor) {
            if (!is_string($sensor)) {
                throw new InvalidRequest('sensors must be a list of sensor names');
            }
            Names::validate($sensor, 'sensor');
        }
        $sensors = array_values(array_unique($sensors));
        sort($sensors);
        return $sensors;
    }

    private static function key(string $name): string
    {
        return mb_strtolower($name);
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
