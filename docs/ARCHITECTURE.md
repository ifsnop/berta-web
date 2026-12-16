# berta-web — Architecture

Web interface over [BERTA](https://github.com/ifsnop/berta) to compute multi-radar coverages and download
collections of KMZ files.

Status: **validated** (2026-12-15, updated 2026-12-16). BERTA changes: done (§8.1), and three pending in BERTA's
own plan (§8.2). Work plan: [PLAN.md](PLAN.md). Contract with BERTA (options, markers, JSON, files):
[BERTA-INTERFACE.md](BERTA-INTERFACE.md).

## 1. Starting decisions

| Topic | Decision |
|---|---|
| Repository | Its own, public (`github.com/ifsnop/berta-web`). BERTA lives **inside** the project as a git submodule in `berta/`, pinned to a commit that is always the latest of BERTA's `master`, and is run as a program (`berta/main.php`). |
| Changes to BERTA | Never made from berta-web. They are written as a plan in BERTA's repository (`BERTA-WEB-PLAN.md`) and carried out by the agent that works on BERTA. |
| Web server | nginx + PHP-FPM in production. In development, `php -S` (PHP's built-in server). |
| Languages | PHP 8.3 on the server, JavaScript (ES modules) in the browser. No build step, no frameworks such as Vue. |
| Libraries | Copied into the repository (`public/vendor/`): no internet access at run time. |
| Persistence | Only directories and files on disk. No database. |
| Users | No login. Everyone who reaches the site sees and can change everything. |
| SASSC data | **Read-only** directory: radar definitions (`.rdb`) and screenings (`.scr`). Never written to. Real data: `radar_db` (150 sensors, `.rdb` files in `rdb/`, screenings in `screenings_*/` with absolute paths). |
| Project | A named set of sensors stored on disk. Its sensors hide the SASSC sensors with the same name. |
| Uploaded screenings | **Version 2** format only. Each creates a new sensor named after the screening's `Site`. |
| Calculation options | `-s` (default `0,400,10`), `-2`, `-1`, `-c`, all chosen by the user, plus how the single-radar output is grouped (by level or by sensor). `-j auto` always. |
| Deployment | Everything on the same machine. Paths in the configuration are relative to the `berta-web` root, or absolute. |
| SASSC path | `sassc` in `config.php`. In development, `berta/spain.tsk` (BERTA's sample data) or the real `radar_db`. |
| Documentation | In English. The interface texts are in Spanish. |

## 2. Overview

```
 Browser (HTML + JS with ES modules)
   │  fetch JSON; polls progress every 2 s
   ▼
 PHP API (public/api/*.php)              ← only reads and writes files, never computes
   │  puts the job in the queue
   ▼
 datos/trabajos/cola/<id>
   ▲  the worker claims it with an atomic rename()
   │
 PHP CLI worker (bin/berta-worker.php, systemd service)
   │  proc_open([setsid, php, berta/main.php, -2, -s, 0,400,10, -d entrada/, -O salida/,
   │             --cache-dir datos/cache, -j, auto, --progress])
   ▼
 BERTA → KMZ in datos/trabajos/<id>/salida/{MONO,MULTI}
```

The interface is independent of the calculation. The API answers in milliseconds and calculations go on even if
the web server restarts. Jobs can be queued at any time.

## 3. Storage on disk

```
berta-web/
├── config.php                  paths (relative or absolute): berta, sassc, datos; retention; number of workers
└── datos/                      (outside git)
    ├── proyectos/<proyecto>/
    │   ├── proyecto.json       display name, description, dates, origin of each sensor
    │   └── sensores/
    │       ├── <sensor>.rdb    the project's sensor definition
    │       └── <sensor>.scr    its screening (uploaded, or copied from SASSC when the range changes)
    ├── trabajos/
    │   ├── cola/<id>           empty marker; id = UTC date + random (order = FIFO)
    │   ├── curso/<id>          marker of a job claimed by a worker
    │   └── <id>/
    │       ├── trabajo.json    request: project, sensors, -s, -1/-2/-c, grouping, date
    │       ├── estado.json     state, current levels and sensors, done/total, ETA, error, PID
    │       ├── entrada/radar_data.rbk/   snapshot of the sensors used (see §4.3)
    │       ├── log.txt         BERTA's stderr
    │       ├── cancelar        if present, the worker stops the job
    │       └── salida/{MONO,MULTI}/…kmz
    ├── tmp/                    uploads being validated (same file system as proyectos/)
    └── cache/                  BERTA's cache, shared by all jobs
```

- **Atomic writes.** Everything is written to a temporary file and then `rename()`d (state JSON, projects and
  sensors). Claiming a job is a `rename()` from `cola/<id>` to `curso/<id>`: no locks needed.
- **Names.** Projects and sensors are validated with `^[a-z0-9][a-z0-9_.-]{0,63}$`. The name is then also a
  directory or file name, and cannot escape its directory.

## 4. Sensors and projects

### 4.1 Sensor resolution

A project's sensors are the SASSC sensors plus the project's own. **When names match, the project's sensor wins**
and hides the SASSC one. The `SASSC` pseudo-project (read-only) shows only the SASSC sensors.

| Action | Effect on disk |
|---|---|
| Change the range of a SASSC sensor | Copies its `.rdb` to `sensores/<name>.rdb` and its screening to `sensores/<name>.scr`, sets the new range in the copy and its `screening:` line to `"<name>.scr"`. Hides the original. |
| Change the range of a project sensor | Rewrites its `.rdb`. |
| Upload a v2 screening | BERTA validates it and generates the `.rdb`. The name comes from the screening's `Site` field. If it matches a SASSC sensor, it hides it. If it matches a project sensor, the interface asks for confirmation before replacing it. |
| Rename a project sensor | Renames `.rdb` and `.scr` and updates the `screening:` line. If it was hiding a SASSC sensor, the original shows again. |
| Delete / reset a project sensor | Deletes its files. If it was hiding a SASSC sensor, the original comes back. |
| Reset the project | Deletes all of `sensores/`: the project is again the same as SASSC. |

The range is `secondaryMaximumRange` and, for radars with a primary, also `primaryMaximumRange` (in NM).
`proyecto.json` stores each sensor's origin (`sassc` with the original range, or `subido`) to show it in the table.

Sensors whose screening does not exist (`screening_existe: false`; the real data has three) are listed but cannot
be selected for a calculation.

### 4.2 Projects (create, rename, delete)

Creating, renaming or deleting a project is creating, renaming or deleting its directory. Jobs keep the name the
project had when they were queued, and their snapshot (§4.3) does not depend on the project, so deleting or
renaming one does not affect its jobs.

### 4.3 Input snapshot of each job

When queuing, the API creates `trabajos/<id>/entrada/radar_data.rbk/` with only the chosen sensors, one entry per
`.rdb` (`x` and `x-psr` come from the same `x.rdb`, given by the `rdb` field of `-l --json`):

- SASSC sensor: symbolic link to its `.rdb` (the screening is resolved next to the real `.rdb`, or through its
  absolute path; see change D).
- Project sensor: copy of the `.rdb` and hard link to the `.scr`. Sensors are never modified in place (a new one is
  written and renamed over), so the hard link keeps the content even if the project changes while the job waits or
  runs.

BERTA's single-radar cache fingerprint is the sha1 of the **content** of the `.rdb` and the `.scr`, not of their
path: an unmodified sensor gives the same fingerprint in SASSC, in any project and in any job, and the cache is
reused.

## 5. Jobs

### 5.1 Life cycle

```
 encolado ──► en_curso ──► terminado
    │            ├──────► fallido     (exit code ≠ 0; the last E> line of the log is shown)
    └────────────┴──────► cancelado
```

1. `POST api/trabajos.php` validates the request, creates `trabajos/<id>/` with `trabajo.json`, `estado.json` and
   the snapshot, and finally the `cola/<id>` marker.
2. The worker takes the oldest marker, moves it to `curso/` and starts BERTA with `proc_open` and an **array** of
   arguments (no shell), in its own process group, with the job directory as the current directory and the
   default `BERTA_JIT`.
3. It reads the `BERTA-TRABAJANDO <fl> [<sensor>]` and `BERTA-NIVEL-TERMINADO <fl>` markers from stdout and rewrites
   `estado.json` at most once per second. **The log text is not parsed**: it can change.
4. When BERTA exits, it saves the final state and the list of KMZ produced, and deletes `curso/<id>`.
5. **Cancel**: the API creates `cancelar` (or deletes the job if it was still queued). The worker checks it every
   second and sends SIGTERM to BERTA's process group; with `-j`, BERTA stops its own processes. BERTA then exits
   with 255, like a failure: the `cancelar` file is what makes the job `cancelado`.
6. **Recovery**: on start, the worker checks `curso/`. A job whose PID is no longer alive is marked `fallido`
   ("interrumpido"), and the interface offers to relaunch it.

### 5.2 Concurrency

One worker, processing jobs one at a time with `-j auto` (BERTA already spreads the levels over the cores according
to CPU and memory). Several calculations at once would share the same 4 cores without finishing any sooner. The
number of workers stays in `config.php` (systemd `berta-worker@N`) in case the machine changes.

### 5.3 Progress in the browser

`GET api/trabajos.php` returns the summary of all jobs (each one's `estado.json`). The interface polls it every 2 s
while there are queued or running jobs, and every 30 s otherwise. Polling is used instead of SSE or WebSockets
because it does not hold a PHP process per open browser, works behind any proxy, and 2 s is enough for
calculations that take minutes.

### 5.4 Downloads and retention

- The user chooses, when creating the job, whether the single-radar output is grouped **by level**
  (`MONO/<level>/`) or **by sensor** (`MONO/<sensor>/`). berta-web passes that choice to BERTA (pending change,
  §8.2), so `salida/` holds only that layout.
- `GET api/descargar.php?id=<id>` builds a ZIP on the fly with everything in `salida/`, as it is (in *store* mode:
  KMZ files are already compressed). `&f=<path>` downloads a single KMZ.
- A finished job may have no KMZ at all (levels without coverage); the interface says so instead of offering an
  empty ZIP.
- `bin/berta-web-limpieza.php` (systemd timer, daily) deletes finished jobs older than `retencion_dias` (default
  30) and the oldest cache files when the cache goes over its maximum size.

## 6. API

All responses are JSON (except downloads). Errors carry `{"error": "..."}` and a 4xx/5xx HTTP code.

| Method and path | Use |
|---|---|
| `GET  api/proyectos.php` | List of projects (plus `SASSC`). |
| `POST api/proyectos.php` | Create `{nombre, descripcion}`. |
| `PATCH api/proyectos.php?p=` | Rename / change the description. |
| `DELETE api/proyectos.php?p=` | Delete. |
| `POST api/proyectos.php?p=&accion=restablecer` | Back to SASSC. |
| `GET  api/sensores.php?p=` | The project's effective sensors: name, lat/lon, type, range, origin, whether it hides a SASSC sensor, whether its screening exists. |
| `PATCH api/sensores.php?p=&s=` | Change the range or rename. |
| `DELETE api/sensores.php?p=&s=` | Delete or reset. |
| `POST api/sensores.php?p=` (multipart) | Upload a v2 screening. |
| `GET  api/trabajos.php` | List and state of the jobs. |
| `POST api/trabajos.php` | Queue `{proyecto, sensores[], pasos, mono, multi, cono, agrupar}`. |
| `DELETE api/trabajos.php?id=` | Cancel (running or queued) or delete (finished). |
| `GET  api/descargar.php?id=[&f=]` | ZIP of the job or a single KMZ. |

The sensor list comes from two runs of `berta/main.php -l --json`: one on SASSC and one on
`proyectos/<p>/sensores/`. The API merges them (the project's wins) and marks the origin and whether it hides a
SASSC sensor. That way it reads the `.rdb` files with the same code as the calculation. **There is no cache**: the
list is read from disk on every request (150 real sensors take 0.07 s), so it always matches the files. Until
BERTA lists an empty directory as `[]` (§8.2), the project's directory is only listed when it has a `.rdb`.

## 7. Interface

A single page (`public/index.html`) with four areas:

1. **Project**: selector with create, rename, delete and reset.
2. **Sensors**: table (filter, sort, multiple selection) and map with each sensor's position and range circle.
   Sensors can also be selected from the map. From here the range is changed, sensors are renamed or reset, and
   screenings are uploaded. Project sensors are told apart from SASSC ones.
3. **New calculation**: steps (min, max, step; default 0, 400, 10), multi-radar (`-2`), single-radar (`-1`) and
   cone of silence (`-c`) check boxes, and the grouping of the single-radar output (by level or by sensor; only
   enabled with `-1`). The Calculate button queues the job.
4. **Jobs**: list with state, progress bar, levels and sensors in progress, time left, and buttons to cancel,
   relaunch, download the ZIP and see the KMZ files.

Libraries (copied into `public/vendor/`, with version and licence in `public/vendor/README.md`):

| Library | For |
|---|---|
| Bootstrap 5 | Layout, modals, alerts, progress bars. |
| Tabulator | Sensor table with filter, sort and selection. |
| Leaflet | Sensor map, with an offline base map (coastlines and borders in GeoJSON, since there is no access to internet tiles). It must cover all the real sensors: the Iberian Peninsula, the Balearic and Canary Islands, Madeira and the Azores (§10, phase 2). |
| JSZip + @tmcw/togeojson | (Phase 5) preview of a KMZ on the map. |

The application's JavaScript is in ES modules (`public/js/*.js`): `api.js` (fetch), `proyectos.js`, `sensores.js`,
`calculo.js`, `trabajos.js`.

## 8. Changes in BERTA

### 8.1 Done

Done in BERTA (PR #3, commit `ef2694a`), each with a check in `tests/verify_fixes.php` (W1–W6). Usage details in
[BERTA-INTERFACE.md](BERTA-INTERFACE.md).

| # | Change | Reason |
|---|---|---|
| A | `--progress`: the main process writes `BERTA-NIVELES <levels> <processes>` on stdout, then `BERTA-TRABAJANDO <fl> [<sensor>]` and `BERTA-NIVEL-TERMINADO <fl>`, with or without `-j`. | Before, only the `-j` processes wrote them, and the coordinator kept them. |
| B | `-l --json`: sensors with name, type, position, the calculation's range and cone, paths of the `.rdb` and the screening, whether it exists and its version. | The API does not duplicate the `.rdb` parsing (primaries come out as `<name>-psr`). |
| C | `--cache-dir DIR` (single- and multi-radar, also in the `-j` processes), and the first 8 characters of the fingerprint in the single-radar cache file name. | The cache was `./cache`, relative to the current directory, and the multi-radar one could not be moved. Two definitions of a sensor with the same name overwrote each other's cache. |
| D | A relative screening path is looked up next to the `.rdb` (also the real one, if it is a link), then from the current directory, then by its name next to the `.rdb`. | An `.rdb` works linked or copied into another directory, and BERTA can run from anywhere. |
| E | `-k F --rdb-dir DIR [--json]`: validates the whole v2 screening and leaves `<name>.rdb` and `<name>.scr` in `DIR`. | Reject a malformed file on upload, not when calculating. Before, `-k` did not validate the azimuths and wrote the `.rdb` in the current directory. |
| F | `-2` without `-1` writes no single-radar output: neither `salida/MONO/` nor the `monoradar` folder of the multi-radar KMZ. Without `-1` or `-2`, single-radar is still BERTA's default. | So that the `-1` and `-2` check boxes mean what they say. Before, `-2` always wrote the single-radar output too. |

### 8.2 Pending

Written as a plan in BERTA's repository, `BERTA-WEB-PLAN.md` (2026-12-16), to be carried out from the BERTA side.

| # | Change | Needed by |
|---|---|---|
| G | `-l` on an empty directory is not an error: `[]` with `--json`, exit 0. | Listing a new project with no sensors (phase 3). |
| H | A calculation that finds no `.rdb` fails (`E>`, exit ≠ 0, nothing on stdout). Today it prints `ERROR …` on stdout and exits 0. | Robustness: a job must never look finished when nothing ran. |
| I | An option to write the single-radar output only by level or only by sensor (today both). | The grouping choice of each job (phase 2). |

## 9. Repository layout

```
berta-web/
├── berta/                BERTA git submodule (composer install inside)
├── config.php            (config.example.php in git)
├── public/               ← DocumentRoot
│   ├── index.html
│   ├── css/  js/  vendor/  data/
│   └── api/  proyectos.php  sensores.php  trabajos.php  descargar.php
├── lib/                  Config.php  Rutas.php  Ficheros.php (atomic writes)
│                         Proyectos.php  Sensores.php  Cola.php  Berta.php (calls to main.php)
├── bin/                  berta-worker.php  berta-web-limpieza.php  encolar.php (command-line tests)
├── systemd/              berta-worker@.service  berta-web-limpieza.{service,timer}
├── tests/                tests of lib/, of the API and of the BERTA contract, on a temporary datos/
├── docs/                 ARCHITECTURE.md  PLAN.md  BERTA-INTERFACE.md
└── datos/                (in .gitignore)
```

## 10. Phases

0. **Changes in BERTA** (§8): A–F done; G–I pending in BERTA's plan.
1. **Queue and worker**: `lib/`, `bin/berta-worker.php` and `bin/encolar.php` to test from the command line with no
   interface.
2. **Minimal interface with SASSC**: list and select sensors, launch, progress, cancel and download the ZIP.
3. **Projects**: create, rename, delete and reset; range change; rename and delete sensors.
4. **v2 screenings**: upload, validation and new sensor in the project.
5. **Improvements**: map with KMZ preview, cleanup by age, installation with systemd and nginx.

Tasks and acceptance criteria for each phase: [PLAN.md](PLAN.md).

## 11. Still to decide

- Real path of the SASSC directory in production (in development, `berta/spain.tsk` or `radar_db`).
- Whether project sensor names may end in `-psr`. A project `.rdb` called `x-psr` would clash with the primary of
  `x.rdb`, which BERTA also calls `x-psr` (the real data already has `grancanaria_psr.rdb`, whose primary is
  `grancanaria_psr-psr`).
