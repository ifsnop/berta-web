# berta-web — Work plan

Plan to implement the [architecture](ARCHITECTURE.md) in phases. Each phase ends with its tests passing and a
commit. The contract with BERTA (options, progress markers, JSON, output files) is in
[BERTA-INTERFACE.md](BERTA-INTERFACE.md): read it before writing `lib/Berta.php` or the worker.

Before starting each phase, update BERTA to its latest version (BERTA-INTERFACE §1) and adapt this plan and the
contract to whatever changed. If berta-web needs something new from BERTA, add it to BERTA's `BERTA-WEB-PLAN.md`
(in the BERTA repository, not in the submodule's working tree) and leave BERTA itself alone.

## Phase 0 — Changes in BERTA

**Done**: BERTA `ef2694a` (PR #3): `--progress`, `-l --json`, `--cache-dir`, `-k … --rdb-dir … --json`, screening
resolution next to the `.rdb`, and `-2` without `-1` writes no single-radar output. Checks W1–W6 in
`berta/tests/verify_fixes.php`. (`php berta/main.php -h | grep -- --progress` prints one line, after
`composer install` inside `berta/`.)

**Pending** in BERTA's `BERTA-WEB-PLAN.md` (ARCHITECTURE §8.2). The phases that need them can start without them,
but are only finished once BERTA has them:

| Change | Phase | Until it lands |
|---|---|---|
| G: `-l` on an empty directory gives `[]` | 3 | Do not list a project directory with no `.rdb`; treat it as no sensors. |
| H: a calculation with no `.rdb` fails | 1 | Cannot happen with a valid snapshot; `Cola::encolar()` already refuses jobs with no sensors. |
| I: single-radar output by level or by sensor | 2 | BERTA writes both layouts; the ZIP takes only the chosen one (`MONO/<level>/` or `MONO/<sensor>/`). Once BERTA has the option, pass it and zip `salida/` as it is. |

## Phase 1 — Queue and worker (no interface)

### Tasks

1. `config.example.php` (in git) and `config.php` (outside git), which returns an array:

   ```php
   return [
       'berta'          => 'berta/main.php',     // relative to the berta-web root, or absolute
       'sassc'          => 'berta/spain.tsk',    // read-only; .rdb at depth 1 or 2 (real data: radar_db)
       'datos'          => 'datos',              // proyectos/, trabajos/, cache/, tmp/
       'php'            => PHP_BINARY,
       'pasos_defecto'  => '0,400,10',
       'agrupar_defecto'=> 'nivel',              // single-radar output: 'nivel' or 'sensor'
       'retencion_dias' => 30,
       'cache_max_gb'   => 5,
       'consulta_ms'    => 2000,                 // progress polling interval in the browser
   ];
   ```

   `lib/Config.php` loads it and turns every relative path into an absolute one from the project root
   (`dirname(__DIR__)`).
2. `lib/Ficheros.php`: `escribirAtomico()` (temporary file in the same directory and `rename()`), `leerJson()`,
   `escribirJson()`, `borrarArbol()`, `idTrabajo()` (`YYYYMMDD-HHMMSS-<6 random hex>`, UTC: sortable = FIFO).
3. `lib/Nombres.php`: validation `^[a-z0-9][a-z0-9_.-]{0,63}$` of projects and sensors (`-psr` is a valid suffix),
   and the name normalisation BERTA applies to `Site` (see BERTA-INTERFACE §3).
4. `lib/Berta.php`: runs BERTA with `proc_open` and an argument array.
   - `listar(string $dir): array` → `-l --json -d $dir` with `BERTA_JIT=0`.
   - `importarScreening(string $scr, string $dirDestino): array` → `-k --rdb-dir --json`.
   - `argumentosCalculo(array $trabajo, string $dirTrabajo): array` → the full array for the calculation,
     including the grouping option once BERTA has it (change I).
   - BERTA error → exception with the last `E>` line of stderr as its message. A `--json` output that cannot be
     decoded is an error too, even with exit code 0 (with a directory with no `.rdb`, `-l` prints `ERROR …` on
     stdout and exits 0 until change G: BERTA-INTERFACE §2).
   - Always absolute paths in the arguments (`-d`, `-O`, `--cache-dir`, `--rdb-dir`): the paths in `-l --json`
     come out as `-d` was given.
5. `lib/Sensores.php` (phase 1, SASSC only): SASSC sensors from `-l --json`, read from disk on every call (**no
   cache**: 150 real sensors take 0.07 s and the list always matches the files). Sensors with
   `screening_existe: false` are listed but cannot be calculated (the real data has three: `screening: ""` or a
   path that is a directory).
6. `lib/Cola.php`:
   - `encolar(array $peticion): string` validates (project, existing sensors with an existing screening, steps
     `min,max,paso` integers with `0 ≤ min ≤ max ≤ 600` and `paso ≥ 1`, at least one of `-1`/`-2`, `agrupar` ∈
     `nivel`, `sensor`), creates `trabajos/<id>/` with `trabajo.json`, `estado.json` (`encolado`) and the snapshot
     `entrada/radar_data.rbk/` (ARCHITECTURE §4.3), and finally `cola/<id>`.
   - `reclamar(): ?string` → the oldest `cola/<id>`, `rename()`d to `curso/<id>`. If the `rename()` fails, another
     worker took it: try the next one.
   - `listar()`, `estado(id)`, `cancelar(id)` (queued: delete the marker and mark `cancelado`; running: create
     `cancelar`), `borrar(id)` (only finished, failed or cancelled).
7. `bin/berta-worker.php`: endless loop.
   - On start: recovery of `curso/` (dead PID → `fallido`, reason "interrumpido").
   - Every second: `reclamar()`. With a job: start BERTA in its own process group (`setsid` as the first element of
     the `proc_open` array: then the PID from `proc_get_status()` is also the group's), current directory = job
     directory, stdout → markers, stderr → `log.txt`.
   - State (at most one write per second): `niveles`, `procesos`, `terminados`, `en_curso` (levels with their
     sensor), `inicio`, `eta_s` (linear on the finished levels), `pid`.
   - `cancelar` present → SIGTERM to the group and, if still alive after 10 s, SIGKILL.
   - When BERTA exits: code 0 → `terminado` with the list of KMZ (paths relative to `salida/`, with their size);
     cancelled → `cancelado`; any other code → `fallido` with the last `E>` line of the log. Delete `curso/<id>`.
     Cancelled versus failed is decided by the presence of `cancelar`, not by the code: BERTA stopped with SIGTERM
     exits 255, like an error. A finished job may have no KMZ at all (levels without coverage, e.g. `-s 0`): the
     interface says so instead of offering an empty ZIP.
   - SIGTERM to the worker: stops the running job (as if cancelled) and exits.
8. `bin/encolar.php`: queues from the command line (`php bin/encolar.php -r "barajas paracuellos1" -s 100,140,20
   -2`) and shows the progress by reading `estado.json` until it ends.

### File formats

`trabajo.json`:

```json
{"id": "20261215-221500-a1b2c3", "creado": "2026-12-15T22:15:00Z", "proyecto": "SASSC",
 "sensores": ["barajas", "paracuellos1"], "pasos": {"min": 0, "max": 400, "paso": 10},
 "mono": true, "multi": true, "cono": false, "agrupar": "nivel"}
```

`estado.json`:

```json
{"estado": "en_curso", "niveles": 41, "procesos": 4, "terminados": [0, 10, 20],
 "en_curso": {"30": "paracuellos1", "40": null}, "inicio": "2026-12-15T22:15:03Z", "eta_s": 312,
 "fin": null, "pid": 12345, "error": null, "kmz": []}
```

`estado` ∈ `encolado`, `en_curso`, `terminado`, `fallido`, `cancelado`.

### Acceptance criteria

- `php bin/encolar.php -r "barajas paracuellos1" -s 100,140,20 -2` with the worker running ends `terminado`, with
  the MULTI KMZ, no `MONO/` (no `-1`), and progress 3/3. With `-1 -2`, MONO and MULTI.
- Two jobs queued one after the other run in order, one after the other.
- Cancelling a long job (`-s 0,400,10`, 10 sensors, empty cache) leaves it `cancelado` in under 15 s, with no live
  `main.php` processes (`pgrep -f berta/main.php`).
- Killing the worker (`kill -9`) halfway through a job and starting it again leaves that job `fallido`
  ("interrumpido") and carries on with the queue.
- Tests in `tests/` (plain PHP, no framework: a `tests/run.php` that runs each `tests/test_*.php` on a temporary
  `datos/`) for `Nombres`, `Ficheros`, `Cola` (queue, concurrent claim with two processes, cancel) and a short
  real end-to-end calculation.
- `tests/test_contrato_berta.php`: checks against the submodule's BERTA everything berta-web takes for granted
  (BERTA-INTERFACE): the fields of `-l --json`, `-k` validating and writing nothing on failure, the `--progress`
  markers, `-2` without `MONO/`, the cache with the fingerprint in its name, and SIGTERM to the group leaving no
  processes. It is what warns that a new BERTA version changed something. Changes G–I get their checks when BERTA
  has them.

## Phase 2 — Minimal interface with SASSC

### Tasks

1. `public/api/` (JSON, `Content-Type: application/json`, errors `{"error": "..."}` with 4xx/5xx):
   `sensores.php` (GET, SASSC only), `trabajos.php` (GET, POST, DELETE), `descargar.php`.
2. `descargar.php?id=` → ZIP on the fly with `ZipArchive` in a temporary file and `readfile()` (or nginx's
   `X-Accel-Redirect` in production). KMZ in *store* mode (`ZipArchive::CM_STORE`). Name: `berta-<id>.zip`. It
   holds what is in `salida/`, with the single-radar output only in the job's grouping (`MONO/<level>/` or
   `MONO/<sensor>/`; see phase 0 until change I lands). Without `-1` there is no `MONO/`. `&f=<path>` → a single
   KMZ: check that the path, once resolved, is inside the job's `salida/`.
3. Libraries in `public/vendor/<library>-<version>/`, copied by hand from their official distributions (no npm in
   the repository). `public/vendor/README.md` with the version, source URL and licence of each:
   - Bootstrap 5.3 (css + js bundle)
   - Tabulator 6 (css + js)
   - Leaflet 1.9 (css + js + images)
4. `public/index.html` + `public/js/*.js` (ES modules, no build):
   - `api.js`: `fetch` with common error handling.
   - `sensores.js`: Tabulator table (name, type, range NM, cone, origin) with filter and multiple selection;
     Leaflet map with a marker per sensor and its range circle; selecting in one marks it in the other. Sensors
     without a screening are shown but cannot be selected.
   - `calculo.js`: steps (min, max, step; default from `config.php`), check boxes `-1`, `-2` (ticked) and `-c`, the
     single-radar grouping (by level / by sensor; default from `config.php`, enabled only with `-1`), and the
     Calculate button (disabled with no sensors, or with `-2` and fewer than 2 sensors).
   - `trabajos.js`: list of jobs with state, progress bar (finished/levels), levels in progress, time left, and
     buttons to cancel, delete, download the ZIP and see the list of KMZ. Polls every `consulta_ms` while there
     are queued or running jobs, and every 30 s otherwise.
5. Offline base map in `public/data/`, built once during development (no internet at run time) from Natural Earth
   1:50m (public domain): land and borders clipped to about 22..48° N, −32..14° E. It must cover every real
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

## Phase 3 — Projects

### Tasks

1. `lib/Proyectos.php`: list, create, rename (`rename()` of the directory; error if the target exists), delete
   (recursive delete), reset (empty `sensores/`), `proyecto.json` (display name, description, dates, origin per
   sensor).
2. `lib/Sensores.php`: a project's effective sensors = SASSC + `proyectos/<p>/sensores/` (the project's wins), read
   from disk on every request. Each sensor with `procedencia` (`sassc`, `sassc-modificado`, `subido`) and `oculta`
   (name of the SASSC sensor it hides). A project with no `.rdb` has no own sensors (BERTA change G).
3. Change the range (in NM, `0 < range ≤ 500`):
   - SASSC sensor: copy its `.rdb` to `sensores/<base>.rdb` and its screening (the resolved `screening` of
     `-l --json`) to `sensores/<base>.scr`, set `screening: "<base>.scr"` and the new range. `<base>` is the
     `.rdb` name (without `-psr`).
   - For `<base>-psr`, change `primaryMaximumRange` of the `<base>` `.rdb`; for the rest, `secondaryMaximumRange`.
   - Project sensor: rewrite its `.rdb` (temporary file and `rename()`).
   - Only the range line is touched (and `screening:` when copying): the rest of the `.rdb` stays the same.
4. Rename a project sensor: rename `.rdb` and `.scr`, update `screening:`. Error if the new name already exists in
   the project. An `.rdb` with a primary renames both its sensors (`x` and `x-psr`).
5. Delete or reset a project sensor: delete `.rdb` and `.scr`; if it was hiding a SASSC sensor, that one shows
   again.
6. Full `proyectos.php` and `sensores.php` API (ARCHITECTURE §6) and interface: project selector, create, rename
   and delete modals with confirmation, and range editing in the table.
7. `SASSC` is a read-only pseudo-project: the API rejects changes to it with 409, and `SASSC` cannot be used as a
   project name.

### Acceptance criteria

- Changing the range of `barajas` in a project changes nothing under the SASSC directory (check with
  `find <sassc> -newer <marker>`), and that project's calculation uses the new range (a different area in the KMZ).
- Resetting the project brings back the SASSC sensors.
- A job queued before the project is changed or deleted calculates with the sensors it had when queued.
- A new project with no sensors of its own lists exactly the SASSC sensors.

## Phase 4 — Uploading v2 screenings

### Tasks

1. `POST api/sensores.php?p=<proyecto>` (multipart, field `screening`): maximum size in `config.php`
   (`subida_max_mb`, default 50; also set `upload_max_filesize`, `post_max_size` and, in nginx,
   `client_max_body_size`).
2. Validate with BERTA in a temporary directory inside `datos/` (`datos/tmp/`, on the same file system as
   `proyectos/`, so that step 4 is a `rename()`): `-k <uploaded> --rdb-dir <tmp> --json`. Error → 422 with BERTA's
   message. Success → the sensor's name.
3. If the name already exists in the project → 409 with the name; the interface asks and repeats with
   `&sustituir=1`. If it matches a SASSC sensor, it is uploaded and hides it (the interface says so).
4. Move `<name>.rdb` and `<name>.scr` from the temporary directory to `sensores/` (the `.scr` first).

### Acceptance criteria

- Uploading `berta/spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr` creates the sensor `exp_le_sesolles` in the
  project, and it can be calculated.
- A version 1 screening (e.g. `barajas.scr`) or one with a malformed obstacle is rejected with BERTA's message and
  leaves no files.

## Phase 5 — Improvements and installation

1. Preview of a KMZ on the map: JSZip + `@tmcw/togeojson` (copied into `vendor/`).
2. `bin/berta-web-limpieza.php`: deletes finished, failed or cancelled jobs older than `retencion_dias`, and the
   oldest files in `datos/cache/` when it goes over `cache_max_gb`.
3. `systemd/berta-worker@.service` (web server user, `Restart=always`, `KillMode=mixed`, `TimeoutStopSec=30`) and
   `systemd/berta-web-limpieza.{service,timer}` (daily).
4. `docs/INSTALL.md`: nginx + PHP-FPM (`root …/public`, `location /api/` to PHP-FPM, block access to everything
   outside `public/`, `client_max_body_size`, `fastcgi_read_timeout` for large downloads), permissions of `datos/`
   (writable by the PHP-FPM user and the worker's, which must be the same), and BERTA updates
   (BERTA-INTERFACE §1).

## Conventions

- PHP 8.3, `declare(strict_types=1);`, no frameworks and no Composer dependencies in berta-web (BERTA has its own
  inside `berta/`).
- JavaScript in ES modules, no build and no npm. Third-party libraries only in `public/vendor/`.
- No user path goes to a shell: `proc_open` with an array. Every name that comes from the web goes through
  `Nombres::validar()` before it becomes part of a path.
- Every write in `datos/` is atomic (temporary file and `rename()`).
- BERTA's log is not parsed (only shown). Progress comes from the stdout markers.
- Documentation (`docs/`, README, CLAUDE.md, commit messages) in English. Interface texts in Spanish. Code and
  comments in Spanish, like BERTA.
