<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Saved sensor selections ("drna centro" = paracuellos1, paracuellos2, alcolea, barajas, madrid). They are global,
 * not per project: a selection names sensors, and each project uses the ones it has. One file per selection,
 * data/selections/<id>.json, written atomically; the id is random, so the name can be any text.
 *
 * A selection also keeps the filter chosen for each sensor that has one ('filters': sensor => filter file name): a
 * sensor and its filter are one choice. Files written before filters have no 'filters': no sensor has a filter.
 */
final class Selections
{
    public const MAX_NAME = 60;
    private const ID_PATTERN = '/^[0-9a-f]{12}$/D';

    public function __construct(private readonly Paths $paths)
    {
    }

    /** @return list<array{id: string, name: string, sensors: list<string>, filters: array<string, string>, created: string, updated: string}> by name */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->paths->selections() . '/*.json') ?: [] as $file) {
            $selection = Files::readJson($file); // null: deleted meanwhile
            if (null !== $selection) {
                $out[] = self::withFilters($selection);
            }
        }
        usort($out, fn (array $a, array $b): int => strcmp(self::key($a['name']), self::key($b['name'])));
        return $out;
    }

    /** @return array{id: string, name: string, sensors: list<string>, created: string, updated: string} */
    public function get(string $id): array
    {
        return self::withFilters(Files::readJson($this->file($id)) ?? throw new InvalidRequest('Selection not found', 404));
    }

    /** As JSON: 'filters' always an object, also when empty. */
    public static function encodable(array $selection): array
    {
        $selection['filters'] = (object) $selection['filters'];
        return $selection;
    }

    private static function withFilters(array $selection): array
    {
        $selection['filters'] = (array) ($selection['filters'] ?? []);
        return $selection;
    }

    /**
     * The selection that gives exactly these sensors with these filters, or null: the one with the same sensors, each
     * with the same filter or none in both, or failing that one whose other sensors the project cannot calculate
     * (using it there ticks only these): it lacks them, or the filter the selection chose for them. If several do,
     * the first by name.
     *
     * @param list<string> $sensors
     * @param array<string, string> $filters sensor => filter file name
     * @param callable(): ?array<string, list<string>> $available sensor => usable filters, for the sensors the project
     *     can calculate; null if the project is gone. Called only if needed
     */
    public function forSensors(array $sensors, array $filters, callable $available): ?array
    {
        $wider = [];
        foreach ($this->all() as $selection) {
            if (array_diff($sensors, $selection['sensors'])) {
                continue;
            }
            foreach ($sensors as $sensor) {
                if (($filters[$sensor] ?? null) !== ($selection['filters'][$sensor] ?? null)) {
                    continue 2;
                }
            }
            if (count($selection['sensors']) === count($sensors)) {
                return $selection;
            }
            $wider[] = $selection;
        }
        $available = $wider ? $available() : null;
        foreach (null === $available ? [] : $wider as $selection) {
            foreach (array_diff($selection['sensors'], $sensors) as $other) {
                $filter = $selection['filters'][$other] ?? null;
                if (isset($available[$other]) && (null === $filter || in_array($filter, $available[$other], true))) {
                    continue 2; // the project could have ticked it too
                }
            }
            return $selection;
        }
        return null;
    }

    /** A selection's name as part of a file name: letters (accents too), digits, '.', '-' and '_'; may be empty. */
    public static function fileName(string $name): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}.-]+/u', '_', $name), '_.-');
    }

    /**
     * @param mixed $sensors a list of sensor names
     * @param mixed $filters sensor => filter file name, for sensors of the list
     */
    public function create(string $name, mixed $sensors = [], mixed $filters = []): array
    {
        $now = self::now();
        $sensors = self::validSensors($sensors);
        $selection = ['id' => bin2hex(random_bytes(6)), 'name' => $this->validName($name), 'sensors' => $sensors,
            'filters' => self::validFilters($filters, $sensors), 'created' => $now, 'updated' => $now];
        $this->write($selection);
        return $selection;
    }

    /**
     * Renames a selection and/or replaces its sensors and their filters.
     *
     * @param mixed $sensors null: unchanged
     * @param mixed $filters null: unchanged (those of sensors no longer in it go)
     */
    public function update(string $id, ?string $name, mixed $sensors, mixed $filters = null): array
    {
        $selection = $this->get($id);
        if (null !== $name) {
            $selection['name'] = $this->validName($name, $id);
        }
        if (null !== $sensors) {
            $selection['sensors'] = self::validSensors($sensors);
        }
        $selection['filters'] = null === $filters
            ? array_intersect_key($selection['filters'], array_flip($selection['sensors']))
            : self::validFilters($filters, $selection['sensors']);
        $selection['updated'] = self::now();
        $this->write($selection);
        return $selection;
    }

    private function write(array $selection): void
    {
        Files::writeJson($this->file($selection['id']), self::encodable($selection));
    }

    /**
     * Each a valid filter name of its sensor (filters.md §1). Whether the file exists is not checked: selections are
     * global, and a filter belongs to a project.
     *
     * @param list<string> $sensors
     * @return array<string, string> by sensor
     */
    private static function validFilters(mixed $filters, array $sensors): array
    {
        if (!is_array($filters) || ([] !== $filters && array_is_list($filters))) {
            throw new InvalidRequest('filters must map sensors to filter names');
        }
        foreach ($filters as $sensor => $filter) {
            if (!in_array((string) $sensor, $sensors, true)) {
                throw new InvalidRequest("A filter for '$sensor', which is not in the selection");
            }
            if (!is_string($filter) || 1 !== preg_match('/^' . preg_quote((string) $sensor, '/') . '\.filter(-[A-Za-z0-9_-]+)?$/D', $filter)) {
                throw new InvalidRequest("Not a filter name of '$sensor': " . (is_string($filter) ? "'$filter'" : 'not text'));
            }
        }
        ksort($filters, SORT_STRING);
        return $filters;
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
