# berta-web — Work plan

Plan to implement the [architecture](ARCHITECTURE.md) in phases. Each phase ends with its tests passing and a
commit. The contract with BERTA (options, progress markers, JSON, output files) is in
[BERTA-INTERFACE.md](BERTA-INTERFACE.md): read it before writing `lib/Berta.php` or the worker.

Before starting each phase, update BERTA to its latest version (BERTA-INTERFACE §1) and adapt this plan and the
contract to whatever changed. If berta-web needs something new from BERTA, add it to BERTA's `BERTA-WEB-PLAN.md`
(in the BERTA repository, not in the submodule's working tree) and leave BERTA itself alone.

## Phase 0 — Changes in BERTA

**Done.** BERTA `ef2694a` (PR #3): `--progress`, `-l --json`, `--cache-dir`, `-k … --rdb-dir … --json`, screening
resolution next to the `.rdb`, and `-2` without `-1` writes no single-radar output (checks W1–W6). BERTA `21e6292`
(PR #4): `-l` on an empty directory gives `[]`, a calculation with no `.rdb` fails, `--mono-layout`, and a
sensor's own `x-psr.rdb` wins over the primary of `x.rdb` (checks W7–W10). The submodule points to `c1bb1e2`.
(`php berta/main.php -h | grep -- --mono-layout` prints one line.)

## Phase 1 — Queue and worker (no interface) — done

### Tasks

1. `config.example.php` (in git) and `config.php` (outside git), which returns an array:

   ```php
   return [
       'berta'          => 'berta/main.php',     // relative to the berta-web root, or absolute
       'sassc'          => '/home/dtorres/radar_db', // read-only; .rdb at depth 1 or 2 (production data)
       'data'           => 'data',               // projects/, jobs/, cache/, tmp/
       'php'            => null,                 // PHP CLI for BERTA; null = PHP_BINDIR/php
       'default_steps'  => '0,400,10',
       'default_grouping' => 'level',          // single-radar output: 'level' or 'sensor'
       'old_job_days'   => 30,                   // ended jobs older than this are offered for deletion
       'cache_max_gb'   => 5,
       'poll_ms'        => 2000,                 // progress polling interval in the browser
   ];
   ```

   `lib/Config.php` loads it and turns every relative path into an absolute one from the project root
   (`dirname(__DIR__)`). The tests use their own configuration, with `sassc` = `berta/spain.tsk` (in git) and a
   temporary `data`.
2. `lib/Files.php`: `writeAtomic()` (temporary file in the same directory and `rename()`), `readJson()`,
   `writeJson()`, `deleteTree()`, `jobId()` (`YYYYMMDD-HHMMSS-<microseconds>-<4 random hex>`, UTC: sortable = FIFO, also
   within one second).
3. `lib/Names.php`: validation `^[a-z0-9][a-z0-9_.-]{0,63}$` of projects and sensors (a name may end in `-psr`),
   and the name normalisation BERTA applies to `Site` (see BERTA-INTERFACE §3).
4. `lib/Berta.php`: runs BERTA with `proc_open` and an argument array.
   - `listSensors(string $dir): array` → `-l --json -d $dir` with `BERTA_JIT=0`.
   - `importScreening(string $scr, string $targetDir): array` → `-k --rdb-dir --json`.
   - `calculationArgs(array $job, string $jobDir): array` → the full array for the calculation,
     including `--mono-layout level|sensor` from the job's grouping.
   - BERTA error → exception with the last `E>` line of stderr as its message. A `--json` output that cannot be
     decoded is an error too, even with exit code 0. An empty directory lists as `[]`.
   - Always absolute paths in the arguments (`-d`, `-O`, `--cache-dir`, `--rdb-dir`): the paths in `-l --json`
     come out as `-d` was given.
5. `lib/Sensors.php` (phase 1, SASSC only): SASSC sensors from `-l --json`, read from disk on every call (**no
   cache**: 150 real sensors take 0.07 s and the list always matches the files). Sensors with
   `screening_existe: false` are listed but cannot be calculated (the real data has three: `screening: ""` or a
   path that is a directory).
6. `lib/Queue.php`:
   - `enqueue(array $request): string` validates (project, existing sensors with an existing screening, steps
     `min,max,step` integers with `0 ≤ min ≤ max ≤ 600` and `step ≥ 1`, at least one of `-1`/`-2`, `grouping` ∈
     `level`, `sensor`), creates `jobs/<id>/` with `job.json`, `status.json` (`queued`) and the
     snapshot `input/radar_data.rbk/` (ARCHITECTURE §4.3), and finally `queue/<id>`.
   - `claim(): ?string` → the oldest `queue/<id>`, `rename()`d to `running/<id>`. If the `rename()` fails, another
     worker took it: try the next one.
   - `all()`, `status(id)`, `cancel(id)` (queued: delete the marker and mark `cancelled`; running: create
     `cancel`), `delete(id)` (only finished, failed or cancelled).
7. `bin/berta-worker.php`: endless loop.
   - On start: recovery of `running/`: a job whose worker (`worker_pid`) is dead → `failed`, reason "interrupted",
     and its BERTA is stopped if still alive. Jobs of other live workers are left alone.
   - Every second: `claim()`. With a job: start BERTA in its own process group (`setsid` as the first element of
     the `proc_open` array: then the PID from `proc_get_status()` is also the group's), current directory = job
     directory, stdout → markers, stderr → `log.txt`.
   - State (at most one write per second): `levels`, `processes`, `done`, `running` (per level: current
     `sensor`, number of `sensors` started, `multi` step, `since`), `started`, `last_done` (when the last level finished), `eta_s`
     (linear on the finished levels), `pid` (BERTA's, also its group), `worker_pid`.
   - `cancel` present → SIGTERM to the group and, if still alive after 10 s, SIGKILL.
   - When BERTA exits: code 0 → `finished` with the list of KMZ (paths relative to `output/`, with their size);
     cancelled → `cancelled`; any other code → `failed` with the cause from the log's `E>` lines (`Berta::jobError()`). Delete `running/<id>`.
     Cancelled versus failed is decided by the presence of `cancel`, not by the code: BERTA stopped with SIGTERM
     exits 255, like an error. A finished job may have no KMZ at all (levels without coverage, e.g. `-s 0`): the
     interface says so instead of offering an empty ZIP.
   - SIGTERM to the worker: stops the running job (`cancelled`, error "worker stopped") and exits.
   - `--until-empty`: exit when the queue is empty (tests and one-off runs).
8. `bin/enqueue.php`: queues from the command line (`php bin/enqueue.php -r "barajas paracuellos1" -s 100,140,20
   -2`) and shows the progress by reading `status.json` until it ends.

### File formats

`job.json`:

```json
{"id": "20261215-221500-123456-a1b2", "created": "2026-12-15T22:15:00Z", "project": "SASSC",
 "sensors": ["barajas", "paracuellos1"], "steps": {"min": 0, "max": 400, "step": 10},
 "mono": true, "multi": true, "cone": false, "grouping": "level"}
```

`status.json`:

```json
{"state": "running", "levels": 41, "processes": 4, "done": [0, 10, 20],
 "running": {"30": {"sensor": "paracuellos1", "sensors": 2, "multi": null, "since": 1797286560}}, "started": "2026-12-15T22:15:03Z",
 "last_done": 1797286571, "eta_s": 312,
 "finished": null, "pid": 12345, "worker_pid": 12340, "error": null, "kmz": []}
```

`state` ∈ `queued`, `running`, `finished`, `failed`, `cancelled`. The interface shows them in Spanish.

### Acceptance criteria

- `php bin/enqueue.php -r "barajas paracuellos1" -s 100,140,20 -2` with the worker running ends `finished`, with
  the MULTI KMZ, no `MONO/` (no `-1`), and progress 3/3. With `-1 -2`, MONO and MULTI.
- Two jobs queued one after the other run in order, one after the other.
- Cancelling a long job (`-s 0,400,10`, 10 sensors, empty cache) leaves it `cancelled` in under 15 s, with no live
  `main.php` processes (`pgrep -f berta/main.php`).
- Killing the worker (`kill -9`) halfway through a job and starting it again leaves that job `failed`
  ("interrupted") and carries on with the queue.
- Tests in `tests/` (plain PHP, no framework: a `tests/run.php` that runs each `tests/test_*.php` on a temporary
  `data/`) for `Names`, `Files`, `Queue` (queue, concurrent claim with two processes, cancel) and a short
  real end-to-end calculation.
- `tests/test_berta_contract.php`: checks against the submodule's BERTA everything berta-web takes for granted
  (BERTA-INTERFACE): the fields of `-l --json`, `[]` for an empty directory, `-k` validating and writing nothing on
  failure, the `--progress` markers, `-2` without `MONO/`, `--mono-layout`, `x-psr.rdb` winning over the primary of
  `x.rdb`, a calculation with no `.rdb` failing, the cache with the fingerprint in its name, and SIGTERM to the group
  leaving no processes. It is what warns that a new BERTA version changed something.

## Phase 2 — Minimal interface with SASSC — done

### Tasks

1. `public/api/` (JSON, `Content-Type: application/json`, errors `{"error": "..."}` with 4xx/5xx):
   `config.php` (GET), `sensors.php` (GET, SASSC only), `jobs.php` (GET, POST, DELETE), `download.php`. Shared code in
   `api/_bootstrap.php`.
2. `download.php?id=` → ZIP on the fly with `ZipArchive` in a temporary file and `readfile()` (or nginx's
   `X-Accel-Redirect` in production). KMZ in *store* mode (`ZipArchive::CM_STORE`). Name: `berta-<id>.zip`. It
   holds `output/` as it is: BERTA already wrote the single-radar output only in the job's grouping (`MONO/<level>/`
   or `MONO/<sensor>/`). Without `-1` there is no `MONO/`. `&f=<path>` → a single
   KMZ: check that the path, once resolved, is inside the job's `output/`.
3. Libraries in `public/vendor/<library>-<version>/`, copied by hand from their official distributions (no npm in
   the repository). `public/vendor/README.md` with the version, source URL and licence of each:
   - Bootstrap 5.3 (css + js bundle)
   - Tabulator 6 (css + js)
   - Leaflet 1.9 (css + js + images)
4. `public/index.html` + `public/js/*.js` (ES modules, no build):
   - `api.js`: `fetch` with common error handling.
   - `sensors.js`: Tabulator table (name, type, range NM, cone, origin) with filter and multiple selection;
     Leaflet map with a marker per sensor and its range circle; selecting in one marks it in the other. Sensors
     without a screening are shown but cannot be selected.
   - `calculation.js`: steps (min, max, step; default from `config.php`), check boxes `-1`, `-2` (ticked) and `-c`, the
     single-radar grouping (by level / by sensor; default from `config.php`, enabled only with `-1`), and the
     Calculate button (disabled with no sensors, or with `-2` and fewer than 2 sensors).
   - `jobs.js`: list of jobs with state, progress bar (finished/levels), levels in progress, time left, and
     buttons to cancel, relaunch (failed or cancelled), delete, download the ZIP and see the list of KMZ. Polls every `poll_ms` while there
     are queued or running jobs, and every 30 s otherwise.
5. Offline base map in `public/geo/basemap.geojson`, built once during development with `tools/make-basemap.php` (no internet at run time) from Natural Earth
   (public domain): land, borders and, for Spain and Portugal, province boundaries, clipped to about 15..72° N,
   −32..45° E (22..48° N, −32..14° E until 2026-12-20). It must cover every real
   sensor and its range circle: the real data has radars in the Canary Islands (27.9° N), Madeira and the Azores
   (−27.1° E), which `berta/tests/measurements/data/iberia-basemap.json` (−14..10° E, 32..48° N) does not cover.
   Record the source and the clipping in `public/vendor/README.md`.
6. Interface texts in Spanish. Numbers in Spanish format (decimal comma).

### Acceptance criteria

- `php -S 127.0.0.1:8080 -t public` serves the application. It works the same with no internet connection (no
  external URL in the HTML or JS: `grep -rn "https\?://" public/ --include=*.html --include=*.js` only finds
  comments or `vendor/`).
- Select 2 sensors, calculate `-s 100,140,20 -2`, watch the bar move and download a ZIP with the KMZ files.
- With `-1` and grouping by sensor, the ZIP has `MONO/<sensor>/` and no `MONO/<level>/`; by level, the opposite.
- With `sassc` pointing to the real data, the map shows all 150 sensors over land and coastlines.
- Cancelling from the interface works.
- `tests/test_api.php`: the endpoints on PHP's built-in server, the ZIP in both groupings (KMZ stored), and no
  download outside the job's `output/`.

## Phase 3 — Projects — done

### Tasks

1. `lib/Projects.php`: list, create, rename (`rename()` of the directory; error if the target exists), delete
   (recursive delete), reset (empty `sensors/`), `project.json` (display name, description, dates, origin per
   sensor).
2. `lib/Sensors.php`: a project's effective sensors = SASSC + `projects/<p>/sensors/` (the project's wins), read
   from disk on every request. Each sensor with `origin` (`sassc`, `sassc-modified`, `uploaded`) and `hides`
   (name of the SASSC sensor it hides). A project with no `.rdb` lists as `[]`.
3. Change the range (in NM, `0 < range ≤ 500`):
   - SASSC sensor: copy its `.rdb` to `sensors/<base>.rdb`, set its `screening:` line to the resolved, absolute
     `screening` of `-l --json` (the SASSC file; **the screening is never copied**, owner's decision 2026-12-16)
     and the new range. `<base>` is the `.rdb` name (without `-psr`).
   - For `<base>-psr`, change `primaryMaximumRange` of the `<base>` `.rdb`; for the rest, `secondaryMaximumRange`.
   - Project sensor: rewrite its `.rdb` (temporary file and `rename()`).
   - Only the range line is touched (and `screening:` when copying): the rest of the `.rdb` stays the same.
4. Rename a project sensor: rename the `.rdb`; for an uploaded sensor, also its `.scr` and `screening:`. Error if
   the new name already exists in the project. An `.rdb` with a primary renames both its sensors (`x` and `x-psr`).
5. Delete or reset a project sensor: delete the `.rdb` and, for an uploaded sensor, its `.scr` (never a SASSC
   screening); if it was hiding a SASSC sensor, that one shows again.
6. Full `projects.php` and `sensors.php` API (ARCHITECTURE §6) and interface: project selector, create, rename
   and delete modals with confirmation, and range editing in the table (double click; a single click selects).
   `lib/Rdb.php` changes one line of an `.rdb`.
7. `SASSC` is a read-only pseudo-project: the API rejects changes to it with 409, and `SASSC` cannot be used as a
   project name.

### Acceptance criteria

- Changing the range of `barajas` in a project changes nothing under the SASSC directory (check with
  `find <sassc> -newer <marker>`), and that project's calculation uses the new range (a different area in the KMZ).
- Resetting the project brings back the SASSC sensors.
- A job queued before the project is changed or deleted calculates with the sensors it had when queued.
- A new project with no sensors of its own lists exactly the SASSC sensors.
- A project sensor renamed `barajas-psr` (or uploaded with that name) is listed and calculated. Renaming a project
  `x-psr` sensor over the primary of an `x.rdb` hides that primary, as ARCHITECTURE §4.1 says.
- `tests/test_projects.php` (61 checks, with calculations) and the project part of `tests/test_api.php` cover these
  criteria; the interface was driven in a headless browser against `radar_db`.

## Phase 4 — Uploading v2 screenings — done

### Tasks

1. `POST api/sensors.php?p=<project>` (multipart, field `screening`): maximum size in `config.php`
   (`upload_max_mb`, default 50; also set `upload_max_filesize`, `post_max_size` and, in nginx,
   `client_max_body_size`).
2. Validate with BERTA in a temporary directory inside `data/` (`data/tmp/`, on the same file system as
   `projects/`, so that step 4 is a `rename()`): `-k <uploaded> --rdb-dir <tmp> --json`. Error → 422 with BERTA's
   message. Success → the sensor's name.
3. If the name already exists in the project → 409 with the name; the interface asks and repeats with
   `&replace=1`. If it matches a SASSC sensor, it is uploaded and hides it (the interface says so).
4. Move `<name>.rdb` and `<name>.scr` from the temporary directory to `sensors/` (the `.scr` first).
5. Interface: "Subir screening" button in projects. The page refuses a file over `upload_max_bytes` (from
   `api/config.php`: the smallest of `upload_max_mb` and PHP's limits) before sending it. BERTA's message names the
   user's file, not the temporary path. Real screenings are about 8 MB: PHP's default limit (2 MB) is too small,
   so the development server needs `-d upload_max_filesize=50M -d post_max_size=55M`.

### Acceptance criteria

- Uploading `berta/spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr` creates the sensor `exp_le_sesolles` in the
  project, and it can be calculated.
- A version 1 screening (e.g. `barajas.scr`) or one with a malformed obstacle is rejected with BERTA's message and
  leaves no files.
- `tests/test_upload.php` (28 checks, through HTTP multipart): both criteria, 409 and `replace=1`, a `Site` that
  hides a SASSC sensor (also `…-PSR`), 413, and a calculation with the uploaded sensors.

## Phase 5 — Improvements and installation — done

1. Preview of a KMZ on the map: JSZip + `@tmcw/togeojson` (copied into `vendor/`). Done: "ver en el mapa" in each
   job's KMZ list draws the KMZ with its colours and legend on the sensor map.
2. `bin/berta-web-cleanup.php` (done, `tests/test_cleanup.php`): deletes the least recently used files in
   `data/cache/` when it goes over `cache_max_gb`, and temporary leftovers older than a day. **It never deletes jobs
   or projects** (owner's decision, 2026-12-16: nothing older than 30 days goes without confirmation): it only
   reports the jobs that ended more than `old_job_days` ago. The job list shows a notice with those jobs, and
   "Revisar y borrar…" lists them and deletes exactly that list once the user confirms.
3. `systemd/berta-worker@.service` (done: service user, `Restart=always`, `KillMode=mixed`, `TimeoutStopSec=30`) and
   `systemd/berta-web-cleanup.{service,timer}` (done, daily at 04:30).
4. `docs/INSTALL.md` (done, with the cleanup timer): nginx + PHP-FPM (`root …/public`, `location /api/` to PHP-FPM, block access to everything
   outside `public/`, `client_max_body_size`, `fastcgi_read_timeout` for large downloads), permissions of `data/`
   (writable by the PHP-FPM user and the worker's, which must be the same), and BERTA updates
   (BERTA-INTERFACE §1).

## After the plan

- Sensor filters by kind (primary, secondary, Mode S) and usage (civil, military, other) on the table and the map;
  selected sensors are never hidden by them (owner's request, 2026-12-16). `tests/test_sensors.php`, and
  `kind`, `usage` and `usage_group` in `tests/test_api.php`.
- Old jobs are never deleted automatically (owner's decision, 2026-12-16; phase 5, item 2).
- SASSC screenings are never copied into a project (owner's decision, 2026-12-16; phase 3, item 3).
  `bin/remove-copied-screenings.php` removes the copies that earlier versions made (`tests/test_remove_copied_screenings.php`).
- A directory under `data/` that cannot be created or written to gives an error naming the user berta-web runs as
  and the owner and mode of the directory, with a pointer to `docs/INSTALL.md` (an installation done as root left
  `data/` owned by root, 2026-12-17). `tests/test_paths.php`; `docs/INSTALL.md` §2 and §9.
- The base map shows Spain's autonomous communities and provinces and Portugal's regions and districts, not only the
  coast (owner's request, 2026-12-17): Natural Earth 1:10m, about 320 KB (`tools/make-basemap.php`,
  `public/vendor/README.md`).
- Two lists (selected and available) were tried on 2026-12-17 and dropped the same day: the owner found them not
  practical. Back to one table with check boxes (owner's request, 2026-12-17; ARCHITECTURE §7):
  - Tabs: "Sensores y cálculo", "Selecciones", "Trabajos" (with its own map for the KMZ preview).
  - The ticked sensors show as chips with an × under "Sensores elegidos".
  - Saved selections ("drna centro"): global, one file each in `data/selections/`, `api/selections.php`; create,
    rename, delete, add and remove sensors, confirmed with "Guardar cambios" or undone with "Cancelar".
    `tests/test_selections.php`, and the selection checks in `tests/test_api.php`.
  - A v2 screening dropped on the sensor card is added to the project and ticked.
- The provinces of the base map were in the file but hidden under the land (`bringToBack()` reversed the layers): the
  base map has its own pane now (`map.js`). The sensor map opens on the Peninsula (owner's request, 2026-12-20).
- Progress detail (owner's question, 2026-12-20): each level in progress shows its sensor, how many have started and
  its time; a level far slower than the finished ones is flagged and the time left is not given (`Queue::withTimes()`,
  `tests/test_progress.php`). Found with 11 radars: FL000 took over 5 min and ended out of memory, the other 40 levels
  78 s. A failed job shows the cause (out of memory), not BERTA's last line (the unfinished levels).
  What needed BERTA is done (`c1bb1e2`, ARCHITECTURE §8.3): the same job now takes 56 s, and `BERTA-MULTI` gives the
  progress of combining the radars.
- User manual in Spanish, `public/manual.html`, linked from the top bar (owner's request, 2026-12-18): projects, how
  they affect the sensors, saved selections, calculations and jobs.
- Coverage filters (BERTA `a8d987e`, its `docs/berta-web-filters-plan.md`; ARCHITECTURE §4.1, §4.3, §8.5): a
  "Filtro" column per sensor, a dialog to manage a project sensor's filters (checked by BERTA before saving; a SASSC
  sensor is copied with all its filters first), `-F` with a copy of each filter in the job's snapshot and in its
  fingerprint, and saved selections that keep each sensor's filter. The sensor map draws the chosen filters' sectors. Tests: `tests/test_filters.php`, checks in
  `test_api` and `test_berta_contract`.
- Name filter buttons with three states, off, only and hide ("Sin ADSB", "Sin PSR"), to hide the ADS-B sensors
  (owner's request, 2026-12-20); a saved state from before (a list) reads as "only".
- Filters shown and edited only as sector tables (no file text, no summary), and "Ver log" on every job: BERTA's
  stderr in a modal (`GET api/jobs.php?id=&log=1`, `public/js/log.js`) (owner's request, 2026-12-21).
- A "Marcados" filter button: all, only the ticked sensors, only the unticked ones (owner's request, 2026-12-21).
- "Nivel primero en el nombre" (BERTA `7d60f93`, `--level-first`; its `docs/berta-web-level-first-plan.md`), ticked by
  default; in the fingerprint; `bin/enqueue.php --no-level-first`.
- Edit a sensor's cone of silence, type and usage in a project, besides its range (✎; `Projects::editSensor()`,
  `tests/test_edit_sensor.php`); ticked sensors first in the table; and the map no longer names the sensors the filters
  hide when they share a position with one that shows (owner's requests, 2026-12-21).
- The sensor map is framed on the ticked sensors and their range circles when it comes into view (owner's request,
  2026-12-21).
- Sensors under a filter's sector can be ticked and show their name, and a check box on the map hides the range circles
  and the sectors (owner's request, 2026-12-22).
- The distances of the filters are on the ground, not slant (owner's decision, 2026-12-22; BERTA `02d864d`): only texts
  here, and a check in `test_berta_contract` that measures them in the KMZ.

## Conventions

- PHP 8.3, `declare(strict_types=1);`, no frameworks and no Composer dependencies in berta-web (BERTA has its own
  inside `berta/`).
- JavaScript in ES modules, no build and no npm. Third-party libraries only in `public/vendor/`.
- No user path goes to a shell: `proc_open` with an array. Every name that comes from the web goes through
  `Names::validate()` before it becomes part of a path.
- Every write in `data/` is atomic (temporary file and `rename()`).
- BERTA's log is not parsed (only shown). Progress comes from the stdout markers.
- English everywhere: documentation (`docs/`, README, CLAUDE.md, commit messages), code, identifiers, file and
  directory names, JSON keys and comments. Only the interface texts are in Spanish (job states included, as
  labels). BERTA's own names stay as BERTA has them: its JSON keys (`nombre`, `screening_existe`…), its progress
  markers and its output files (`MONO/`, `MULTI/`, `sensores.txt`).
- Owner's requests of 2026-12-20 (ARCHITECTURE §7):
  - The base map covers Europe, North Africa and part of the Middle East, not only the countries next to Spain: about
    1.7 MB, 500 KB compressed. Only Spain and Portugal have internal boundaries.
  - The sensor card has two tabs, "Lista" and "Mapa", so the map can be large.
  - Name filter (ADSB, PSR), off by default. The search text now applies to the map too, and no filter or text hides a
    ticked sensor.
  - "Quitar del mapa" in the KMZ preview.
- The same calculation is not done twice while nothing has changed (owner's request, 2026-12-20; ARCHITECTURE §5.1):
  `Queue::enqueueOnce()`, `Berta::codeFingerprint()`, `tests/test_reuse.php`. The fingerprint takes 0.3 s with 11 real
  radars and 2.7 s with all of them.
- Both maps draw the coast, so land and water are told apart (owner's request, 2026-12-20): `coast()` in `map.js`, from
  the land's outline and the file's `bbox`, with nothing more to download.
- A job's ZIP carries the name of the saved selection with its sensors (owner's request, 2026-12-20; ARCHITECTURE §5):
  `Selections::forSensors()`, `tests/test_selections.php`, `tests/test_api.php`.
- Check box "Omitir leyenda", ticked by default, for KMZ files without the colour legend (owner's request, 2026-12-20):
  `no_legend` in the job, BERTA's `--no-legend` (`a5c5cc7`, ARCHITECTURE §8.4). `bin/enqueue.php --legend` includes it.
