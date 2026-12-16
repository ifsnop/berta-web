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
}
