<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * The sensors a job can use. Read from disk with BERTA on every call: there is no cache, so the list always
 * matches the files (150 real sensors take 0.07 s).
 */
final class Sensors
{
    public const SASSC = 'SASSC';

    /** Kinds for the interface's filter. */
    public const PRIMARY = 'primary';
    public const SECONDARY = 'secondary';
    public const MODE_S = 'modes';

    /** Usage groups for the interface's filter. */
    public const CIVIL = 'civil';
    public const MILITARY = 'military';
    public const OTHER = 'other';

    /**
     * A sensor's kind, from BERTA's tipo (the .rdb's radarType, shared by x and its primary x-psr) and psr: the
     * primary of an .rdb is primary; otherwise Mode S if the type says ModeS (ADS-B and WAM .rdb are ModeS too),
     * secondary if it says secondary, else primary (an .rdb with only a primary).
     *
     * @param array<string, mixed> $sensor a sensor of BERTA's -l --json
     */
    public static function kind(array $sensor): string
    {
        $type = strtolower((string) ($sensor['tipo'] ?? ''));
        if ($sensor['psr'] ?? false) {
            return self::PRIMARY;
        }
        if (str_contains($type, 'modes')) {
            return self::MODE_S;
        }
        return str_contains($type, 'secondary') ? self::SECONDARY : self::PRIMARY;
    }

    /** The usage group of an .rdb's usage line ("civil en-route", "civil approach", "military"…). */
    public static function usageGroup(?string $usage): string
    {
        $usage = strtolower(trim((string) $usage));
        return match (true) {
            str_starts_with($usage, 'civil') => self::CIVIL,
            str_starts_with($usage, 'military') || str_starts_with($usage, 'militar') => self::MILITARY,
            default => self::OTHER,
        };
    }

    /**
     * The .rdb's usage line. Read here rather than by BERTA: the calculation does not use it, so the list and the
     * calculation cannot disagree about it.
     */
    private static function usage(string $rdb): ?string
    {
        $content = @file_get_contents($rdb);
        return false === $content ? null : Rdb::get($content, Rdb::USAGE);
    }

    public function __construct(
        private readonly Config $config,
        private readonly Berta $berta,
        private readonly Paths $paths,
    ) {
    }

    /**
     * The SASSC sensors, each with origin 'sassc'.
     *
     * @return array<string, array<string, mixed>> by sensor name
     */
    public function sassc(): array
    {
        $sensors = [];
        foreach ($this->berta->listSensors($this->config->string('sassc')) as $sensor) {
            $sensor['origin'] = 'sassc';
            $sensor['usage'] = self::usage((string) $sensor['rdb']);
            $sensor['base'] = basename((string) $sensor['rdb'], '.rdb');
            $sensor['hides'] = null;
            $sensors[(string) $sensor['nombre']] = $sensor;
        }
        return $sensors;
    }

    /**
     * A project's effective sensors: SASSC's plus the project's own, and the project's win (ARCHITECTURE §4.1).
     * A project .rdb hides every SASSC sensor of the SASSC .rdb with the same file name, and any SASSC sensor with
     * the same name as one of its sensors (x-psr.rdb hides the primary of SASSC's x.rdb).
     * Each sensor carries 'origin' (sassc, sassc-modified, uploaded), 'base' (its .rdb name) and 'hides' (the SASSC
     * sensor it hides, or null).
     *
     * @return array<string, array<string, mixed>> by sensor name
     */
    public function forProject(string $project): array
    {
        $sassc = $this->sassc();
        if (self::SASSC === $project) {
            return $sassc;
        }
        $dir = $this->paths->project($project);
        $meta = Files::readJson("$dir/project.json");
        if (null === $meta) {
            throw new InvalidRequest("Project not found: '$project'", 404);
        }
        $own = [];
        foreach ($this->berta->listSensors("$dir/sensors") as $sensor) {
            $name = (string) $sensor['nombre'];
            $base = basename((string) $sensor['rdb'], '.rdb');
            if (isset($own[$name]) && $own[$name]['base'] === $name) {
                continue; // x-psr.rdb wins over the primary of x.rdb, as in BERTA (change J)
            }
            $sensor['base'] = $base;
            $sensor['usage'] = self::usage((string) $sensor['rdb']);
            $sensor['origin'] = 'sassc' === ($meta['sensors'][$base]['origin'] ?? null) ? 'sassc-modified' : 'uploaded';
            $sensor['original_range_nm'] = $meta['sensors'][$base]['original_range_nm'][$name] ?? null;
            $sensor['hides'] = isset($sassc[$name]) ? $name : null;
            $own[$name] = $sensor;
        }
        $ownBases = array_flip(array_column($own, 'base'));
        foreach ($sassc as $name => $sensor) {
            if (isset($own[$name]) || isset($ownBases[$sensor['base']])) {
                unset($sassc[$name]);
            }
        }
        $all = $sassc + $own;
        ksort($all, SORT_STRING);
        return $all;
    }

    /**
     * A project's sensors as api/sensors.php gives them: English keys, no server paths, and each sensor's filters
     * [{name, label, error, sectors}].
     *
     * @return list<array<string, mixed>>
     */
    public function forApi(string $project): array
    {
        $sensors = [];
        foreach ($this->forProject($project) as $s) {
            $sensors[] = [
                'name' => $s['nombre'],
                'base' => $s['base'],
                'identifier' => $s['identificador'],
                'type' => $s['tipo'],
                'kind' => self::kind($s),
                'usage' => $s['usage'],
                'usage_group' => self::usageGroup($s['usage']),
                'psr' => (bool) $s['psr'],
                'lat' => (float) $s['lat'],
                'lon' => (float) $s['lon'],
                'range_nm' => $s['alcance_nm'],
                'original_range_nm' => $s['original_range_nm'] ?? null,
                'cone_deg' => $s['cono_grados'],
                'origin' => $s['origin'],
                'hides' => $s['hides'],
                'screening_ok' => (bool) $s['screening_existe'],
                'screening_version' => $s['screening_version'],
                // label: what follows ".filter-" ('' for the plain <sensor>.filter); error: why it cannot be used, or null
                'filters' => array_map(static fn (array $f): array => [
                    'name' => $f['nombre'],
                    'label' => (string) preg_replace('/^\.filter-?/', '', substr($f['nombre'], strlen((string) $s['nombre']))),
                    'error' => $f['error'],
                    'sectors' => $f['sectores'],
                    // whether the file has comments of its own, which saving from the editor's table drops
                    'comments' => self::hasComments(dirname((string) $s['rdb']) . '/' . $f['nombre']),
                ], $s['filtros'] ?? []),
            ];
        }
        return $sensors;
    }

    /** Whether a filter file has a "#" comment, other than the header berta-web writes. */
    private static function hasComments(string $file): bool
    {
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_contains($line, '#') && trim($line) !== Projects::SECTORS_HEADER) {
                return true;
            }
        }
        return false;
    }
}
