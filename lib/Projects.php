<?php

declare(strict_types=1);

namespace BertaWeb;

/**
 * Projects (ARCHITECTURE §4): projects/<name>/project.json and sensors/<base>.rdb. The SASSC directory is only ever
 * read. Sensor files are never changed in place: a new file is written and renamed over the old one, so a job's
 * copy keeps the content it was queued with.
 *
 * Screenings are not the user's to change (owner's decision): a SASSC sensor brought into a project to change its
 * range keeps using the SASSC screening, named by its absolute path in the project's .rdb, and is never copied.
 * Only an uploaded screening is the project's own, as sensors/<base>.scr next to its .rdb.
 *
 * Coverage filters (BERTA's docs/filters.md) are files next to the .rdb: <sensor>.filter or <sensor>.filter-<label>.
 * They travel with the sensor (owner's decision): copying a SASSC sensor into the project copies all the filters of
 * the sensors of its .rdb, and changing a SASSC sensor's filter copies the sensor first, as changing its range does.
 */
final class Projects
{
    public const MAX_RANGE_NM = 500;
    /** From the vertical: 0 removes nothing, and with 90 nothing is left when the cone is subtracted. */
    public const MAX_CONE_DEG = 90;
    /** What a radarType and a usage may be set to: the values SASSC uses. */
    public const TYPES = ['ModeS', 'secondary', 'primary', 'primary/ModeS', 'primary/secondary'];
    public const USAGES = ['civil en-route', 'civil approach', 'civil', 'military', 'simulated'];
    public const FILTER_LABEL_PATTERN = '/^[A-Za-z0-9_-]*$/D'; // empty: the plain <sensor>.filter
    public const MAX_FILTER_BYTES = 65536;

    public function __construct(
        private readonly Paths $paths,
        private readonly Sensors $sensors,
        private readonly Berta $berta,
    ) {
    }

    /** @return list<array<string, mixed>> every project, by name */
    public function all(): array
    {
        $projects = [];
        foreach (scandir($this->paths->projects()) ?: [] as $entry) {
            if (Names::isValid($entry) && null !== ($meta = $this->meta($entry, false))) {
                $projects[] = $meta + ['sensor_files' => count(glob($this->paths->project($entry) . '/sensors/*.rdb') ?: [])];
            }
        }
        usort($projects, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $projects;
    }

    /** @return array<string, mixed> */
    public function create(string $name, string $description = ''): array
    {
        $this->validateNewName($name);
        $dir = $this->paths->project($name);
        if (file_exists($dir)) {
            throw new InvalidRequest("A project called '$name' already exists", 409);
        }
        $tmp = $this->paths->projects() . '/.tmp-' . bin2hex(random_bytes(4));
        mkdir("$tmp/sensors", 0775, true);
        $now = self::now();
        $meta = ['name' => $name, 'description' => self::description($description), 'created' => $now, 'modified' => $now,
            'sensors' => new \stdClass()];
        Files::writeJson("$tmp/project.json", $meta);
        if (!@rename($tmp, $dir)) {
            Files::deleteTree($tmp);
            throw new InvalidRequest("A project called '$name' already exists", 409);
        }
        return $this->meta($name);
    }

    /**
     * Renames a project and/or changes its description. Jobs keep the name the project had when they were queued.
     *
     * @return array<string, mixed>
     */
    public function update(string $name, ?string $newName, ?string $description): array
    {
        $this->requireProject($name);
        if (null !== $newName && $newName !== $name) {
            $this->validateNewName($newName);
            $target = $this->paths->project($newName);
            if (file_exists($target)) {
                throw new InvalidRequest("A project called '$newName' already exists", 409);
            }
            if (!@rename($this->paths->project($name), $target)) {
                throw new \RuntimeException("Cannot rename project '$name'");
            }
            $name = $newName;
        }
        $this->changeMeta($name, function (array $meta) use ($name, $description): array {
            $meta['name'] = $name;
            if (null !== $description) {
                $meta['description'] = self::description($description);
            }
            return $meta;
        });
        return $this->meta($name);
    }

    public function delete(string $name): void
    {
        $this->requireProject($name);
        Files::deleteTree($this->paths->project($name));
    }

    /** Deletes every sensor of the project: it is the same as SASSC again. */
    public function reset(string $name): void
    {
        $this->requireProject($name);
        $sensors = $this->paths->project($name) . '/sensors';
        foreach (scandir($sensors) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                Files::deleteTree("$sensors/$entry");
            }
        }
        $this->changeMeta($name, function (array $meta): array {
            $meta['sensors'] = [];
            return $meta;
        });
    }

    /** Changes a sensor's range (editSensor). */
    public function setRange(string $project, string $sensor, float $rangeNm): void
    {
        $this->editSensor($project, $sensor, ['range_nm' => $rangeNm]);
    }

    /**
     * Changes what the user may of a sensor's .rdb: any of its range, cone of silence, type and usage. Everything is
     * checked before anything is written. A SASSC sensor's .rdb is first copied into the project, with its screening
     * line set to the SASSC screening's absolute path (the screening is not copied); then only those lines change.
     *
     * x and its primary x-psr come from one .rdb: each has its own range and cone (the primary* lines for x-psr), and
     * they share the type and the usage. A type without a primary leaves the .rdb without x-psr; its filters stay on
     * disk and count again if the primary comes back.
     *
     * @param array<string, mixed> $changes range_nm, cone_deg, type (TYPES), usage (USAGES)
     */
    public function editSensor(string $project, string $sensor, array $changes): void
    {
        $this->requireProject($project);
        if ([] === $changes || [] !== array_diff(array_keys($changes), ['range_nm', 'cone_deg', 'type', 'usage'])) {
            throw new InvalidRequest('Give range_nm, cone_deg, type or usage');
        }
        foreach (['range_nm', 'cone_deg'] as $key) {
            if (isset($changes[$key]) && !is_int($changes[$key]) && !is_float($changes[$key])) {
                throw new InvalidRequest("$key must be a number");
            }
        }
        if (array_key_exists('range_nm', $changes) && !($changes['range_nm'] > 0 && $changes['range_nm'] <= self::MAX_RANGE_NM)) {
            throw new InvalidRequest('The range must be more than 0 and at most ' . self::MAX_RANGE_NM . ' NM');
        }
        if (array_key_exists('cone_deg', $changes)
            && (null === $changes['cone_deg'] || !($changes['cone_deg'] >= 0 && $changes['cone_deg'] <= self::MAX_CONE_DEG))) {
            throw new InvalidRequest('The cone of silence must be between 0 and ' . self::MAX_CONE_DEG . ' degrees');
        }
        foreach (['type' => self::TYPES, 'usage' => self::USAGES] as $key => $values) {
            if (array_key_exists($key, $changes) && !in_array($changes[$key], $values, true)) {
                throw new InvalidRequest("$key must be one of: " . implode(', ', $values));
            }
        }
        $data = $this->sensor($project, $sensor);
        $base = (string) $data['base'];
        $lines = [];
        if (isset($changes['range_nm'])) {
            $lines[$data['psr'] ? Rdb::PRIMARY_RANGE : Rdb::SECONDARY_RANGE] = Rdb::formatRange((float) $changes['range_nm']);
        }
        if (isset($changes['cone_deg'])) {
            // BERTA takes the primary's cone only for the x-psr it makes from x.rdb: an x-psr.rdb uses the secondary's.
            $lines[$sensor === "$base-psr" ? Rdb::PRIMARY_CONE : Rdb::SECONDARY_CONE] = Rdb::formatRange((float) $changes['cone_deg']);
        }
        if (isset($changes['type'])) {
            $lines[Rdb::TYPE] = $changes['type'];
        }
        if (isset($changes['usage'])) {
            $lines[Rdb::USAGE] = $changes['usage'];
        }
        $change = static function (string $rdb) use ($lines): string {
            foreach ($lines as $key => $value) {
                $rdb = Rdb::put($rdb, $key, $value);
            }
            return $rdb;
        };
        if ('sassc' === $data['origin']) {
            $this->copyFromSassc($project, $data, $change);
            return;
        }
        $path = $this->paths->project($project) . "/sensors/$base.rdb";
        Files::writeAtomic($path, $change($this->read($path)));
        $this->changeMeta($project, static fn (array $meta): array => $meta);
    }

    /**
     * Copies a SASSC sensor's .rdb into the project, with its screening line set to the SASSC screening's absolute path
     * (the screening is not copied), and all the filters of the sensors of that .rdb. The filters go first and the .rdb
     * last, so the sensor never shows in the project without them.
     *
     * @param array<string, mixed> $data the SASSC sensor (forProject())
     * @param callable(string): string|null $change applied to the .rdb's content before it is written
     */
    private function copyFromSassc(string $project, array $data, ?callable $change = null): void
    {
        if (!$data['screening_existe']) {
            throw new InvalidRequest("Sensor '{$data['nombre']}' has no screening");
        }
        $base = (string) $data['base'];
        $dir = $this->paths->project($project) . '/sensors';
        // BERTA's resolved path (absolute, since berta-web passes absolute directories): the same file SASSC uses.
        $content = Rdb::set($this->read((string) $data['rdb']), Rdb::SCREENING, (string) $data['screening']);
        $content = null === $change ? $content : $change($content);
        $original = [];
        foreach ($this->sensors->sassc() as $name => $s) {
            if ($s['base'] !== $base) {
                continue;
            }
            $original[$name] = $s['alcance_nm'];
            foreach ($s['filtros'] ?? [] as $filter) { // malformed ones too: they are the sensor's
                $from = dirname((string) $s['rdb']) . '/' . $filter['nombre'];
                Files::writeAtomic("$dir/{$filter['nombre']}", $this->read($from));
            }
        }
        Files::writeAtomic("$dir/$base.rdb", $content);
        $this->changeMeta($project, function (array $meta) use ($base, $original): array {
            $meta['sensors'][$base] = ['origin' => 'sassc', 'original_range_nm' => $original, 'copied' => self::now()];
            return $meta;
        });
    }

    /**
     * Adds or replaces a filter of a sensor: <sensor>.filter-<label>, or <sensor>.filter with an empty label. BERTA
     * checks it first, in a temporary directory with the sensor's .rdb (filters.md §4.2): a rejected filter writes
     * nothing and does not copy a SASSC sensor into the project. $oldLabel renames: the old file goes once the new
     * one is written.
     *
     * @param string|list<array<int|string, int|float|string>> $content the file's text, or its sectors (six values each)
     * @return string the filter's file name
     */
    public function saveFilter(string $project, string $sensor, string $label, string|array $content, bool $replace,
        ?string $oldLabel = null): string
    {
        $this->requireProject($project);
        $data = $this->sensor($project, $sensor);
        $name = self::filterName($sensor, $label);
        $oldName = null === $oldLabel ? null : self::filterName($sensor, $oldLabel);
        $text = is_string($content) ? $content : self::sectorsText($content);
        if (strlen($text) > self::MAX_FILTER_BYTES) {
            throw new InvalidRequest('A filter has at most ' . self::MAX_FILTER_BYTES . ' bytes');
        }
        $existing = array_column($data['filtros'] ?? [], 'nombre');
        if (null !== $oldName && !in_array($oldName, $existing, true)) {
            throw new InvalidRequest("Sensor '$sensor' has no filter '$oldName'", 404);
        }
        if (in_array($name, $existing, true) && !$replace && $name !== $oldName) {
            throw new InvalidRequest("Sensor '$sensor' already has the filter '$name'", 409, ['name' => $name]);
        }
        $this->checkFilter($data, $name, $text);
        if ('sassc' === $data['origin']) {
            $this->copyFromSassc($project, $data);
        }
        $dir = $this->paths->project($project) . '/sensors';
        Files::writeAtomic("$dir/$name", $text);
        if (null !== $oldName && $oldName !== $name) {
            @unlink("$dir/$oldName");
        }
        $this->changeMeta($project, static fn (array $meta): array => $meta);
        return $name;
    }

    /** Deletes a filter of a sensor; a SASSC sensor is copied into the project first, with its filters. */
    public function deleteFilter(string $project, string $sensor, string $label): void
    {
        $this->requireProject($project);
        $data = $this->sensor($project, $sensor);
        $name = self::filterName($sensor, $label);
        if (!in_array($name, array_column($data['filtros'] ?? [], 'nombre'), true)) {
            throw new InvalidRequest("Sensor '$sensor' has no filter '$name'", 404);
        }
        if ('sassc' === $data['origin']) {
            $this->copyFromSassc($project, $data);
        }
        @unlink($this->paths->project($project) . "/sensors/$name");
        $this->changeMeta($project, static fn (array $meta): array => $meta);
    }

    /** The text of a filter of a sensor, comments included, for editing. */
    public function filterText(string $project, string $sensor, string $label): string
    {
        $data = $this->sensor($project, $sensor);
        $name = self::filterName($sensor, $label);
        if (!in_array($name, array_column($data['filtros'] ?? [], 'nombre'), true)) {
            throw new InvalidRequest("Sensor '$sensor' has no filter '$name'", 404);
        }
        return $this->read(dirname((string) $data['rdb']) . "/$name");
    }

    /** <sensor>.filter or <sensor>.filter-<label>, after checking the label (filters.md §4.3). */
    public static function filterName(string $sensor, string $label): string
    {
        if (1 !== preg_match(self::FILTER_LABEL_PATTERN, $label) || strlen($label) > 64) {
            throw new InvalidRequest("Invalid filter name '$label': letters without accents, digits, '_' and '-'");
        }
        return '' === $label ? "$sensor.filter" : "$sensor.filter-$label";
    }

    /**
     * A filter file from its sectors: one line each, the six values in BERTA's order, with a decimal point and no
     * exponent (filters.md §4.3). BERTA checks the values.
     *
     * @param list<array<int|string, int|float|string>> $sectors
     */
    /** The first line of a filter written from sectors; not a comment of the user's (Sensors::forApi). */
    public const SECTORS_HEADER = '# rho_ini, rho_fin (NM), theta_ini, theta_fin (grados), fl_ini, fl_fin';

    public static function sectorsText(array $sectors): string
    {
        $lines = [self::SECTORS_HEADER];
        foreach ($sectors as $sector) {
            if (!is_array($sector) || 6 !== count($sector)) {
                throw new InvalidRequest('Each sector has six values');
            }
            $values = [];
            foreach (array_values($sector) as $value) {
                if (!is_int($value) && !is_float($value)) {
                    throw new InvalidRequest('The values of a sector are numbers');
                }
                $values[] = is_int($value) ? (string) $value
                    : rtrim(rtrim(number_format($value, 9, '.', ''), '0'), '.');
            }
            $lines[] = implode(', ', $values);
        }
        return implode("\n", $lines) . "\n";
    }

    /** Has BERTA list a filter next to a link to the sensor's .rdb; throws with BERTA's message if it is malformed. */
    private function checkFilter(array $data, string $name, string $text): void
    {
        $tmp = $this->paths->tmp() . '/filter-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0775, true);
        try {
            symlink((string) $data['rdb'], "$tmp/" . basename((string) $data['rdb']));
            file_put_contents("$tmp/$name", $text);
            $listed = null;
            foreach ($this->berta->listSensors($tmp) as $sensor) {
                foreach ($sensor['filtros'] ?? [] as $filter) {
                    if ($filter['nombre'] === $name && $sensor['nombre'] === $data['nombre']) {
                        $listed = $filter;
                    }
                }
            }
            if (null === $listed) {
                throw new InvalidRequest("BERTA does not take '$name' as a filter of '{$data['nombre']}'", 422);
            }
            if (null !== $listed['error']) {
                throw new InvalidRequest((string) $listed['error'], 422);
            }
        } finally {
            Files::deleteTree($tmp);
        }
    }

    /**
     * The filters of the sensors of an .rdb, by file name. Not by a file name pattern: next to x.rdb, x-psr.filter*
     * belongs to an x-psr.rdb if there is one.
     *
     * @return list<array{0: string, 1: string}> [sensor, filter file name]
     */
    private function filtersOfBase(string $project, string $base): array
    {
        $out = $own = [];
        foreach ($this->sensors->forProject($project) as $name => $sensor) {
            if ($sensor['base'] === $base && 'sassc' !== $sensor['origin']) {
                foreach ($sensor['filtros'] ?? [] as $filter) {
                    $out[] = [(string) $name, (string) $filter['nombre']];
                }
                $own[$name] = true;
            }
        }
        // Filters of a primary the .rdb no longer has (its type was changed): still this .rdb's.
        $psr = "$base-psr";
        $dir = $this->paths->project($project) . '/sensors';
        if (!isset($own[$psr]) && !file_exists("$dir/$psr.rdb")) {
            foreach (scandir($dir) ?: [] as $file) {
                if (1 === preg_match('/^' . preg_quote($psr, '/') . '\.filter(-[A-Za-z0-9_-]+)?$/D', $file)) {
                    $out[] = [$psr, $file];
                }
            }
        }
        return $out;
    }

    /**
     * Renames a project sensor's .rdb, its filters, and its screening when it is the project's own (uploaded): an .rdb
     * with a primary renames both its sensors, x and x-psr, and their filters. A screening that is SASSC's stays where
     * it is.
     */
    public function renameSensor(string $project, string $sensor, string $newBase): void
    {
        $this->requireProject($project);
        Names::validate($newBase, 'sensor name');
        $data = $this->sensor($project, $sensor);
        if ('sassc' === $data['origin']) {
            throw new InvalidRequest("'$sensor' is a SASSC sensor: only the project's own sensors can be renamed", 409);
        }
        $base = (string) $data['base'];
        if ($newBase === $base) {
            return;
        }
        $dir = $this->paths->project($project) . '/sensors';
        if (file_exists("$dir/$newBase.rdb") || file_exists("$dir/$newBase.scr")) {
            throw new InvalidRequest("The project already has a sensor called '$newBase'", 409);
        }
        $content = $this->read("$dir/$base.rdb");
        $filters = $this->filtersOfBase($project, $base);
        $ownScreening = self::ownScreening($data, $dir);
        if (null !== $ownScreening) {
            $content = Rdb::set($content, Rdb::SCREENING, "$newBase.scr");
            if (!@link($ownScreening, "$dir/$newBase.scr")) {
                throw new \RuntimeException("Cannot rename the screening of '$base'");
            }
        }
        foreach ($filters as [$name, $filter]) { // x.filter* and x-psr.filter* follow x.rdb
            $renamed = $newBase . substr($name, strlen($base)) . substr($filter, strlen($name));
            if (!@rename("$dir/$filter", "$dir/$renamed")) {
                throw new \RuntimeException("Cannot rename the filter '$filter'");
            }
        }
        Files::writeAtomic("$dir/$newBase.rdb", $content);
        @unlink("$dir/$base.rdb");
        if (null !== $ownScreening) {
            @unlink($ownScreening);
        }
        $this->changeMeta($project, function (array $meta) use ($base, $newBase): array {
            if (isset($meta['sensors'][$base])) {
                $entry = $meta['sensors'][$base];
                if (isset($entry['original_range_nm'])) {
                    // The names of the original SASSC sensors stay as they were, for reference.
                    $entry['renamed_from'] = $base;
                }
                unset($meta['sensors'][$base]);
                $meta['sensors'][$newBase] = $entry;
            }
            return $meta;
        });
    }

    /**
     * Adds a sensor from a v2 screening (PLAN phase 4). BERTA validates the whole file and writes the .rdb and .scr
     * into a temporary directory under data/tmp (same file system), which are then renamed into the project,
     * screening first. Nothing is left behind if BERTA rejects the file.
     *
     * @param string $file the uploaded file (it is not changed)
     * @param string $fileName its name on the user's computer, for messages
     * @param bool $replace whether a project sensor with the same name may be replaced
     * @return array{name: string, hides: ?string, replaced: bool}
     */
    public function uploadScreening(string $project, string $file, string $fileName, bool $replace): array
    {
        $this->requireProject($project);
        $staging = $this->paths->tmp() . '/upload-' . bin2hex(random_bytes(6));
        mkdir($staging, 0775, true);
        try {
            try {
                $sensor = $this->berta->importScreening($file, $staging);
            } catch (BertaError $e) {
                throw new InvalidRequest(str_replace($file, $fileName, $e->getMessage()), 422);
            }
            $name = (string) $sensor['nombre'];
            if (!Names::isValid($name) || !is_file("$staging/$name.rdb") || !is_file("$staging/$name.scr")) {
                throw new InvalidRequest("The screening's Site gives the sensor name '$name', which is not valid here", 422);
            }
            $dir = $this->paths->project($project) . '/sensors';
            $own = array_filter($this->sensors->forProject($project), static fn (array $s): bool => 'sassc' !== $s['origin']);
            $exists = file_exists("$dir/$name.rdb") || isset($own[$name]);
            if ($exists && !$replace) {
                throw new InvalidRequest("The project already has a sensor called '$name'", 409, ['name' => $name]);
            }
            $sassc = $this->sensors->sassc();
            if (!@rename("$staging/$name.scr", "$dir/$name.scr") || !@rename("$staging/$name.rdb", "$dir/$name.rdb")) {
                throw new \RuntimeException("Cannot move the sensor '$name' into the project");
            }
            $this->changeMeta($project, function (array $meta) use ($name, $fileName): array {
                $meta['sensors'][$name] = ['origin' => 'uploaded', 'file' => mb_substr(basename($fileName), 0, 200),
                    'uploaded' => self::now()];
                return $meta;
            });
            return ['name' => $name, 'hides' => isset($sassc[$name]) ? $name : null, 'replaced' => $exists];
        } finally {
            Files::deleteTree($staging);
        }
    }

    /** Deletes a project sensor (its .rdb, screening and filters). A SASSC sensor it hid, with its own filters, shows again. */
    public function deleteSensor(string $project, string $sensor): void
    {
        $this->requireProject($project);
        $data = $this->sensor($project, $sensor);
        if ('sassc' === $data['origin']) {
            throw new InvalidRequest("'$sensor' is a SASSC sensor: there is nothing to reset", 409);
        }
        $base = (string) $data['base'];
        $dir = $this->paths->project($project) . '/sensors';
        $ownScreening = self::ownScreening($data, $dir);
        foreach ($this->filtersOfBase($project, $base) as [, $filter]) {
            @unlink("$dir/$filter");
        }
        @unlink("$dir/$base.rdb");
        if (null !== $ownScreening) {
            @unlink($ownScreening); // never a SASSC screening
        }
        $this->changeMeta($project, function (array $meta) use ($base): array {
            unset($meta['sensors'][$base]);
            return $meta;
        });
    }

    /**
     * Removes the SASSC screenings that earlier versions copied into the project when a SASSC sensor's range changed
     * (before f507297). For each such sensor (origin 'sassc' in project.json) whose project .scr is byte for byte
     * the SASSC screening of the same .rdb, the .rdb is rewritten to name the SASSC screening by its absolute path,
     * and only then the copy is deleted. Uploaded screenings, and copies that differ from SASSC's, are left alone.
     *
     * @return list<array{sensor: string, action: string, detail: string}> one entry per project .rdb with its own .scr
     */
    public function removeCopiedScreenings(string $project, bool $dryRun = false): array
    {
        $this->requireProject($project);
        $dir = $this->paths->project($project) . '/sensors';
        $origins = (array) (Files::readJson($this->paths->project($project) . '/project.json')['sensors'] ?? []);
        $sasscByBase = [];
        foreach ($this->sensors->sassc() as $s) {
            $sasscByBase[$s['base']] ??= $s;
        }
        $report = [];
        foreach ($this->sensors->forProject($project) as $sensor) {
            $base = (string) $sensor['base'];
            if ('sassc' === $sensor['origin'] || isset($report[$base]) || null === ($own = self::ownScreening($sensor, $dir))) {
                continue; // a SASSC sensor, the x-psr of an .rdb already seen, or no screening of its own
            }
            $entry = ['sensor' => $base, 'action' => 'kept'];
            $source = $sasscByBase[$base] ?? null;
            if ('sassc' !== ($origins[$base]['origin'] ?? null)) {
                $entry['detail'] = 'uploaded screening: the project\'s own';
            } elseif (null === $source || !($source['screening_existe'] ?? false)) {
                $entry['detail'] = 'copied from SASSC, but SASSC no longer has this sensor or its screening';
            } elseif (sha1_file($own) !== sha1_file((string) $source['screening'])) {
                $entry['detail'] = 'differs from the SASSC screening ' . $source['screening'];
            } else {
                $entry['action'] = $dryRun ? 'would remove' : 'removed';
                $entry['detail'] = basename($own) . ' → ' . $source['screening'];
                if (!$dryRun) {
                    $rdb = "$dir/$base.rdb";
                    Files::writeAtomic($rdb, Rdb::set($this->read($rdb), Rdb::SCREENING, (string) $source['screening']));
                    @unlink($own);
                }
            }
            $report[$base] = $entry;
        }
        return array_values($report);
    }

    /** @return array<string, mixed>|null */
    public function meta(string $name, bool $required = true): ?array
    {
        $meta = Files::readJson($this->paths->project($name) . '/project.json');
        if (null === $meta && $required) {
            throw new InvalidRequest("Project not found: '$name'", 404);
        }
        if (null !== $meta) {
            unset($meta['sensors']);
            $meta['name'] = $name;
        }
        return $meta;
    }

    private function requireProject(string $name): void
    {
        if (Sensors::SASSC === $name) {
            throw new InvalidRequest('SASSC is read-only: create a project to change sensors', 409);
        }
        $this->meta(Names::validate($name, 'project'));
    }

    private function validateNewName(string $name): void
    {
        Names::validate($name, 'project name');
        if ('sassc' === strtolower($name)) {
            throw new InvalidRequest("'$name' is reserved for the SASSC data", 409);
        }
    }

    /** @return array<string, mixed> */
    private function sensor(string $project, string $sensor): array
    {
        $all = $this->sensors->forProject($project);
        if (!isset($all[$sensor])) {
            throw new InvalidRequest("Unknown sensor in project '$project': '$sensor'", 404);
        }
        return $all[$sensor];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function changeMeta(string $name, callable $change): void
    {
        $path = $this->paths->project($name) . '/project.json';
        $meta = Files::readJson($path) ?? [];
        $meta['sensors'] = (array) ($meta['sensors'] ?? []);
        $meta = $change($meta);
        $meta['modified'] = self::now();
        $meta['sensors'] = (object) $meta['sensors'];
        Files::writeJson($path, $meta);
    }

    private function read(string $path): string
    {
        $content = @file_get_contents($path);
        if (false === $content) {
            throw new \RuntimeException("Cannot read $path");
        }
        return $content;
    }

    /**
     * The sensor's screening file when it is the project's own (inside its sensors/ directory), or null when it is
     * SASSC's or anywhere else.
     *
     * @param array<string, mixed> $sensor
     */
    private static function ownScreening(array $sensor, string $dir): ?string
    {
        $screening = realpath((string) ($sensor['screening'] ?? ''));
        $own = realpath($dir);
        return false !== $screening && false !== $own && dirname($screening) === $own && is_file($screening) ? $screening : null;
    }


    private static function description(string $text): string
    {
        return mb_substr(trim($text), 0, 500);
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
