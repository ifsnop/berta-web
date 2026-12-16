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

    public function __construct(private readonly Config $config, private readonly Berta $berta)
    {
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
            $sensors[(string) $sensor['nombre']] = $sensor;
        }
        return $sensors;
    }

    /**
     * The effective sensors of a project. Phase 1: only the SASSC pseudo-project.
     *
     * @return array<string, array<string, mixed>> by sensor name
     */
    public function forProject(string $project): array
    {
        if (self::SASSC === $project) {
            return $this->sassc();
        }
        Names::validate($project, 'project');
        throw new InvalidRequest("Project not found: '$project'", 404);
    }
}
