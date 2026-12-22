# berta-web — Architecture

Web interface over [BERTA](https://github.com/ifsnop/berta) to compute multi-radar coverages and download
collections of KMZ files.

Status: **validated** (2026-12-15, updated 2026-12-16). BERTA changes: all done (§8). Work plan: [PLAN.md](PLAN.md). Contract with BERTA (options, markers, JSON, files):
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
| SASSC path | `sassc` in `config.php`. In production, the `radar_db` directory used now (`/home/dtorres/radar_db`). The tests use `berta/spain.tsk` (BERTA's sample data, in git). |
| Language | Documentation, code, identifiers, file names and comments in English. Only the interface texts are in Spanish. |

## 2. Overview

```
 Browser (HTML + JS with ES modules)
   │  fetch JSON; polls progress every 2 s
   ▼
 PHP API (public/api/*.php)              ← only reads and writes files, never computes
   │  puts the job in the queue
   ▼
 data/jobs/queue/<id>
   ▲  the worker claims it with an atomic rename()
   │
 PHP CLI worker (bin/berta-worker.php, systemd service)
   │  proc_open([setsid, php, berta/main.php, -1, -2, -s, 0,400,10, --mono-layout, level,
   │             -d input/, -O output/, --cache-dir data/cache, -j, auto, --progress])
   ▼
 BERTA → KMZ in data/jobs/<id>/output/{MONO,MULTI}
```

The interface is independent of the calculation. The API answers in milliseconds and calculations go on even if
the web server restarts. Jobs can be queued at any time.

## 3. Storage on disk

```
berta-web/
├── config.php                  paths (relative or absolute): berta, sassc, data; old_job_days, cache_max_gb, upload_max_mb
└── data/                       (outside git)
    ├── projects/<project>/
    │   ├── project.json        display name, description, dates, origin of each sensor
    │   └── sensors/
    │       ├── <sensor>.rdb    the project's sensor definition
    │       ├── <sensor>.scr    its screening, only for an uploaded sensor (SASSC screenings are never copied)
    │       └── <sensor>.filter[-<label>]  its coverage filters (BERTA's docs/filters.md), next to its .rdb
    ├── jobs/
    │   ├── queue/<id>          empty marker; id = UTC date + random (order = FIFO)
    │   ├── running/<id>        marker of a job claimed by a worker
    │   └── <id>/
    │       ├── job.json        request: project, sensors, -s, -1/-2/-c, legend, level first, grouping, filters, date; fingerprint
    │       ├── status.json     state, current levels and sensors, done/total, ETA, error, PID
    │       ├── input/radar_data.rbk/   snapshot of the sensors and filters used (see §4.3)
    │       ├── log.txt         BERTA's stderr ("Ver log" in the jobs tab)
    │       ├── cancel          if present, the worker stops the job
    │       └── output/{MONO,MULTI}/…kmz
    ├── selections/<id>.json    a saved sensor selection: {id, name, sensors, filters, created, updated}; global
    ├── tmp/                    uploads being validated (same file system as projects/)
    └── cache/                  BERTA's cache, shared by all jobs
```

- **Atomic writes.** Everything is written to a temporary file and then `rename()`d (state JSON, projects and
  sensors). Claiming a job is a `rename()` from `queue/<id>` to `running/<id>`: no locks needed.
- **Names.** Projects and sensors are validated with `^[a-z0-9][a-z0-9_.-]{0,63}$`. The name is then also a
  directory or file name, and cannot escape its directory.

## 4. Sensors and projects

### 4.1 Sensor resolution

A project's sensors are the SASSC sensors plus the project's own. **When names match, the project's sensor wins**
and hides the SASSC one. The `SASSC` pseudo-project (read-only) shows only the SASSC sensors.

| Action | Effect on disk |
|---|---|
| Change the range of a SASSC sensor | Copies its `.rdb` to `sensors/<name>.rdb`, sets the new range in the copy and its `screening:` line to the SASSC screening's absolute path. **The screening is not copied**: a screening is not the user's to change, unlike an `.rdb` (owner's decision, 2026-12-16). Hides the original. |
| Change the range of a project sensor | Rewrites its `.rdb`. |
| Change the cone of silence, type or usage | As the range, for SASSC and project sensors, alone or together (`Projects::editSensor()`; owner's request, 2026-12-21, above all for uploaded sensors, whose `.rdb` BERTA writes as Mode S, 45°, civil en-route). Only those lines change. Cone 0 to 90 degrees from the vertical; type and usage, one of the values SASSC uses (`Projects::TYPES`, `USAGES`). A type with a primary makes `x-psr` appear; without it `x-psr` goes, and its filters stay on disk until the primary is back or the sensor is deleted. |
| Upload a v2 screening | BERTA validates it and generates the `.rdb`. The name comes from the screening's `Site` field. If it matches a SASSC sensor, it hides it. If it matches a project sensor, the interface asks for confirmation before replacing it. |
| Rename a project sensor | Renames the `.rdb`; for an uploaded sensor, also its `.scr` and the `screening:` line (a SASSC screening stays where it is). If it was hiding a SASSC sensor, the original shows again. |
| Delete / reset a project sensor | Deletes its files. If it was hiding a SASSC sensor, the original comes back. |
| Reset the project | Deletes all of `sensors/`: the project is again the same as SASSC. |
| Add, change or delete a filter of a SASSC sensor | Copies the sensor as for a range change, with **every filter of its `.rdb`'s sensors** (`x.filter*` and `x-psr.filter*`, malformed ones too), then makes the change in the copy (owner's decision, 2026-12-20). SASSC is never written. |
| Add or change a filter of a project sensor | BERTA checks it first (§6): a malformed filter writes nothing (422 with BERTA's `línea N: …`). Written atomically; a rename unlinks the old name. |
| Rename / delete a project sensor with filters | Its filters (`<base>.filter*` and `<base>-psr.filter*`) are renamed or deleted with its `.rdb`. A separate `x-psr.rdb`'s filters are its own. |

The range is `secondaryMaximumRange` and, for radars with a primary, also `primaryMaximumRange` (in NM). The cone is
`secondaryConeOfSilence`, and `primaryConeOfSilence` for the `x-psr` BERTA makes from `x.rdb` (an `x-psr.rdb` of its own
uses the primary range but the secondary cone). `radarType` and `usage` are shared by `x` and `x-psr`.
`project.json` stores each sensor's origin (`sassc` with the original range, or `uploaded`) to show it in the table.

**Filters.** A sensor may have coverage filters: files next to its `.rdb`, `<sensor>.filter` or
`<sensor>.filter-<label>`, each a list of sectors (ground range, azimuth, flight levels) removed from its coverage.
The secondary and the primary have separate filters (`x.filter…`, `x-psr.filter…`). A calculation uses at most one
per sensor, chosen in the sensor table ("Sin filtro" by default).

Sensors whose screening does not exist (`screening_existe: false`; the real data has three) are listed but cannot
be selected for a calculation.

**Names ending in `-psr`.** A user may give a sensor any valid name, including one ending in `-psr`. BERTA names
the primary of `x.rdb` `x-psr` too, so a project `x-psr.rdb` hides that primary, by the same rule: the project's
sensor wins. The secondary `x` stays visible. BERTA applies the same rule (change J): with `x.rdb` (with a primary)
and `x-psr.rdb` in the same input, `x-psr` comes from `x-psr.rdb`, with an `N>` warning. So a job may select `x`
and the project's `x-psr` together.

### 4.2 Projects (create, rename, delete)

Creating, renaming or deleting a project is creating, renaming or deleting its directory. Jobs keep the name the
project had when they were queued, and their snapshot (§4.3) does not depend on the project, so deleting or
renaming one does not affect its jobs.

### 4.3 Input snapshot of each job

When queuing, the API creates `jobs/<id>/input/radar_data.rbk/` with only the chosen sensors, one entry per
`.rdb` (`x` and `x-psr` come from the same `x.rdb`, given by the `rdb` field of `-l --json`):

- SASSC sensor: symbolic link to its `.rdb` (the screening is resolved next to the real `.rdb`, or through its
  absolute path; see change D).
- Project sensor: copy of the `.rdb`, plus a hard link to its `.scr` when the screening is the project's own
  (uploaded). A SASSC sensor whose range was changed names the SASSC screening by its absolute path, which BERTA
  reads in place, as for any SASSC sensor. Sensors are never modified in place (a new one is written and renamed
  over), so the copy keeps the content even if the project changes while the job waits or runs.
- Each chosen filter: a **copy** next to its `.rdb` or link, also for a SASSC sensor. BERTA looks for filters only in
  the directory of the `.rdb` it is given, not next to a link's real file; and a copy cannot change while the job
  waits. `x` and `x-psr` share their `.rdb` entry but each copies its own filter.

BERTA's single-radar cache fingerprint is the sha1 of the **content** of the `.rdb` and the `.scr`, not of their
path: an unmodified sensor gives the same fingerprint in SASSC, in any project and in any job, and the cache is
reused.

## 5. Jobs

### 5.1 Life cycle

```
 queued ──► running ──► finished
    │         ├──────► failed     (exit code ≠ 0; the last E> line of the log is shown)
    └─────────┴──────► cancelled
```

1. `POST api/jobs.php` validates the request, creates `jobs/<id>/` with `job.json`, `status.json` and
   the snapshot, and finally the `queue/<id>` marker.
   **Nothing is calculated twice** (owner's request, 2026-12-20): `job.json` has a fingerprint of everything the
   result depends on: the request (project, sensors in any order, levels, options; the grouping only with `-1`, the legend only with `-2`, the level first always), the
   **content** of each `.rdb`, screening and chosen filter (and the filter's name), and BERTA's code (its `.php` files and `composer.lock`). If a finished
   job has the same one, the API answers 200 with that job (`reused: true`) instead of 201 with a new one, and the
   interface shows it in the list; so it does with a job that is running or queued. Failed, cancelled and deleted
   jobs do not count, nor do jobs queued before there were fingerprints. `bin/enqueue.php` does the same. To
   calculate again anyway, delete the job first.
2. The worker takes the oldest marker, moves it to `running/` and starts BERTA with `proc_open` and an **array** of
   arguments (no shell), in its own process group, with the job directory as the current directory and the
   default `BERTA_JIT`. `log.txt` starts with that command (`berta-web> …`), so the log shows whether `-F` and the
   options went in.
   **The worker restarts itself when berta-web's code changes** (2026-12-21): PHP keeps the code a process started
   with, and a worker left running after an update built BERTA's command the old way: filters chosen in the
   interface (new code) were silently left out of the calculation. Between jobs, `Worker::codeVersion()` (names,
   sizes and dates of `lib/*.php` and `bin/*.php`) is compared with the one at start; if it changed, the worker
   `pcntl_exec`s itself, same PID and arguments. A running job is never interrupted by this.
3. It reads the `BERTA-TRABAJANDO <fl> [<sensor>]`, `BERTA-MULTI <fl> <step> <steps>` and
   `BERTA-NIVEL-TERMINADO <fl>` markers from stdout and rewrites
   `status.json` at most once per second. **The log text is not parsed**: it can change.
4. When BERTA exits, it saves the final state and the list of KMZ produced, and deletes `running/<id>`.
5. **Cancel**: the API creates `cancel` (or deletes the job if it was still queued). The worker checks it every
   second and sends SIGTERM to BERTA's process group; with `-j`, BERTA stops its own processes. BERTA then exits
   with 255, like a failure: the `cancel` file is what makes the job `cancelled`.
6. **Recovery**: on start, the worker checks `running/`. A job whose worker (`worker_pid` in `status.json`) is no
   longer alive is marked `failed` ("interrupted"), its BERTA is stopped if it still runs, and the interface offers
   to relaunch it. Jobs of other live workers are left alone.

### 5.2 Concurrency

One worker, processing jobs one at a time with `-j auto` (BERTA already spreads the levels over the cores according
to CPU and memory). Several calculations at once would share the same 4 cores without finishing any sooner. The
number of workers stays in `config.php` (systemd `berta-worker@N`) in case the machine changes.

### 5.3 Progress in the browser

`GET api/jobs.php` returns the summary of all jobs (each one's `status.json`). The interface polls it every 2 s
while there are queued or running jobs, and every 30 s otherwise. Polling is used instead of SSE or WebSockets
because it does not hold a PHP process per open browser, works behind any proxy, and 2 s is enough for
calculations that take minutes.

For each level in progress it shows the sensor, how many have started or how far it is in combining the radars, and
the time it has taken. `Queue::withTimes()`
adds the times when the list is read, so they advance even while BERTA writes no markers. If a level takes over 30 s
and 3 times the mean of the finished ones, it is flagged and no time left is given: it would be wrong.

### 5.4 Downloads and old jobs

- The user chooses, when creating the job, whether the single-radar output is grouped **by level**
  (`MONO/<level>/`) or **by sensor** (`MONO/<sensor>/`). berta-web passes that choice to BERTA (`--mono-layout`,
  change I), so `output/` holds only that layout.
- `GET api/download.php?id=<id>` builds a ZIP on the fly with everything in `output/`, as it is (in *store* mode:
  KMZ files are already compressed). `&f=<path>` downloads a single KMZ.
  The ZIP is `berta-<selection>-<id>.zip` when a saved selection has the job's sensors (owner's request, 2026-12-20),
  `berta-<id>.zip` otherwise. The selection is looked up when downloading, not kept in the job, so one saved or
  renamed after the calculation counts. Sensors of the selection that the project cannot calculate are ignored.
- A finished job may have no KMZ at all (levels without coverage); the interface says so instead of offering an
  empty ZIP.
- **Nothing the user made is deleted automatically** (owner's decision, 2026-12-16): projects only with "Borrar"
  and jobs only with "Borrar" or, for ended jobs older than `old_job_days` (default 30, counted from when they
  ended; 0 = no notice), with the notice at the top of the job list: "Revisar y borrar…" shows the exact list and
  deletes that list once the user confirms.
- `bin/berta-web-cleanup.php` (systemd timer, daily; `lib/Cleanup.php`) deletes only what is not user data: the
  least recently used cache files (latest of access and modification time) when the cache goes over `cache_max_gb`
  (down to 90 %; 0 = no limit), and temporary leftovers older than a day. It reports the old jobs in its log.
  `--dry-run` only reports.

## 6. API

All responses are JSON (except downloads). Errors carry `{"error": "..."}` and a 4xx/5xx HTTP code.

| Method and path | Use |
|---|---|
| `GET  api/config.php` | Settings the interface needs: default steps and grouping, polling interval, maximum level, maximum upload size. |
| `GET  api/projects.php` | List of projects: `SASSC` first (`readonly: true`), then the projects by name. |
| `POST api/projects.php` | Create `{name, description}`. |
| `PATCH api/projects.php?p=` | Rename / change the description. |
| `DELETE api/projects.php?p=` | Delete. |
| `POST api/projects.php?p=&action=reset` | Back to SASSC. |
| `GET  api/sensors.php?p=` | The project's effective sensors: name, lat/lon, type, `kind` (`primary`, `secondary`, `modes`), `usage` (the `.rdb`'s line) and `usage_group` (`civil`, `military`, `other`), range, origin, whether it hides a SASSC sensor, whether its screening exists, and its `filters` `[{name, label, error, sectors, comments}]`. |
| `GET  api/filters.php?p=&s=&label=` | A filter's text `{name, text}`, comments included (`label` empty: the plain `<sensor>.filter`). |
| `POST api/filters.php?p=&s=` | Add `{label, text \| sectors}`: 201 with the sensor list; 409 if it exists; 422 with BERTA's message if malformed. A SASSC sensor is copied into the project first. |
| `PUT  api/filters.php?p=&s=` | Replace `{label, text \| sectors, old_label?}` (`old_label`: rename it). Answers with the sensor list. |
| `DELETE api/filters.php?p=&s=&label=` | Delete. Answers with the sensor list. |
| `PATCH api/sensors.php?p=&s=` | `{range_nm?, cone_deg?, type?, usage?}` changes the sensor (a SASSC one is copied into the project first; one wrong value and nothing is written); `{name}` renames a project sensor's `.rdb`. Answers with the new sensor list. |
| `DELETE api/sensors.php?p=&s=` | Delete a project sensor (a SASSC one it hid shows again). Answers with the new sensor list. |
| `POST api/sensors.php?p=[&replace=1]` (multipart, field `screening`) | Upload a v2 screening: 201 `{name, hides, replaced, sensors}`; 409 `{error, name}` if the project has that sensor (repeat with `replace=1`); 422 with BERTA's message if it rejects the file; 413 if too large. |
| `GET  api/jobs.php` | List and state of the jobs. |
| `POST api/jobs.php` | Queue `{project, sensors[], steps, mono, multi, cone, no_legend, grouping, filters?}`; `filters` maps a chosen sensor to one of its usable filters (`-F`). |
| `GET  api/jobs.php?id=&log=1` | `{log, truncated}`: the job's `log.txt` (BERTA's stderr), its last MB if longer, from a whole line. |
| `DELETE api/jobs.php?id=` | Cancel (running or queued) or delete (finished). |
| `GET  api/download.php?id=[&f=]` | ZIP of the job or a single KMZ. |
| `GET  api/selections.php` | The saved sensor selections, by name: `[{id, name, sensors, filters, created, updated}]` (`filters`: `{sensor: filter}`, always an object). |
| `POST api/selections.php` | Create `{name, sensors, filters?}`: 201; 409 if the name is taken (ignoring case). |
| `PATCH api/selections.php?id=` | Rename and/or replace the sensors and filters `{name?, sensors?, filters?}`. |
| `DELETE api/selections.php?id=` | Delete. |

Changes to `SASSC` (and the project name `sassc`, in any case) are rejected with 409; a name already taken, 409; an
unknown project or sensor, 404.

The sensor list comes from two runs of `berta/main.php -l --json`: one on SASSC and one on
`projects/<p>/sensors/`. The API merges them (the project's wins) and marks the origin and whether it hides a
SASSC sensor. That way it reads the `.rdb` files with the same code as the calculation. **There is no cache**: the
list is read from disk on every request (150 real sensors take 0.07 s), so it always matches the files. A
project with no sensors of its own lists as `[]` (change G). A project `.rdb` hides every SASSC sensor of the SASSC
`.rdb` with the same file name and any SASSC sensor with the same name; between two project `.rdb`, `x-psr.rdb` wins
over the primary of `x.rdb` (as in BERTA, change J).

A filter is checked **before** it is written: the API lists a temporary directory under `data/tmp/` holding a link
to the sensor's `.rdb` and the new filter, and refuses it with BERTA's `error` for it. The project's files are never
left with a filter BERTA would reject because of an edit made here (one copied from SASSC may already be).

## 7. Interface

A single page (`public/index.html`): the project bar on top, and three tabs under it (owner's request, 2026-12-17:
one page could not hold the sensors, the jobs and the saved selections at once). The tab shown is kept in the
address (`#sensores`, `#selecciones`, `#trabajos`).

1. **Project** (top bar, the context of every tab): selector with create, rename, delete and reset.
2. **Sensors** ("Sensores y cálculo" tab, left), in two tabs under the same filters (owner's request, 2026-12-20: side
   by side the map was too small to pick sensors on): **Lista**, one table with a check box per sensor (filter, sort,
   multiple selection), and **Mapa**, with each sensor's position and range circle (ticked ones in red). The tab used
   last is kept in `localStorage`. Sensors can also be ticked from the map, which opens on the Iberian Peninsula (owner's request, 2026-12-20; the islands are a zoom
   away) and then keeps the user's view. Each time the map comes into view with ticked sensors, it is centred on them
   with room for all their range circles (`fitTicked()`; owner's request, 2026-12-21); ticking on the map moves nothing. From here the range is changed, sensors are renamed or reset, and screenings are uploaded.
   Project sensors are told apart from SASSC ones (an "Origen" column: SASSC, modificado, subido). The range
   and the cone are edited in the table with a double click (a single click ticks the row), and the texts say that the
   cone's angle is measured from the vertical (owner's request, 2026-12-21); ✎ opens a dialog with the range, the cone,
   the type and the usage; renaming (Aa) and deleting are buttons on the project's own sensors.
   **The ticked sensors come first, then the rest**, each part by name (owner's request, 2026-12-21): still one table,
   sorted again on each change of ticks; sorting by another column keeps the ticked ones first. Changes are confirmed in Bootstrap modals. **A v2 screening dropped on the sensor card**
   (or chosen with "Subir screening") is added to the project and ticked; in SASSC a drop is refused with a message,
   since screenings go into a project.
   Filters by kind (Primario, Secundario, Modo S), usage (Civil, Militar, Otros) and name (ADSB, PSR; off by
   default). Each name button cycles through three states (owner's request, 2026-12-20:
   there was no way to hide the ADS-B sensors, which BERTA types as Mode S like 64 Mode S radars): off; "only" (the
   name contains that text, in any case; with both, either of them); and "Sin ADSB"/"Sin PSR", which hides those whose
   name contains it. A **Marcados** button (owner's request, 2026-12-21) cycles "Todos" → "Solo marcados" (only the
   ticked sensors, whatever the other filters say) → "Sin marcar" (only the unticked ones that pass the other filters;
   the one case where a ticked sensor hides) → "Todos"; it is not kept, as the ticks are not. The other filters are
   kept in `localStorage`. On the map, a marker shared by several sensors (34 of the 94 real positions have a radar and
   its ADS-B) shows while one of them is shown, and its tooltip and popup name only those. They and the search text all apply together, to the table and the map; **a selected sensor is always shown**, whatever the
   filters and the text (owner's decision, 2026-12-20), and hides when deselected if they exclude it. "Select all" selects only the rows the filters show. Kind comes from BERTA's
   `tipo` and `psr` (`Sensors::kind()`: the `-psr` of an `.rdb` is primary; otherwise Mode S if the type says
   ModeS, ADS-B and WAM included; secondary if it says secondary; else primary). Usage is read by berta-web from the
   `.rdb`'s `usage:` line: BERTA's JSON does not carry it, and the calculation does not use it, so the list and the
   calculation cannot disagree.
   A **"Filtro" column** chooses each sensor's coverage filter for the calculation: "Sin filtro" first and by
   default, malformed filters disabled with BERTA's error as their tooltip. Choosing one does not tick the sensor
   (a cell never changes the selection, as with the range); it applies while the sensor is ticked. In a
   project its ✎/+ button opens a dialog (`filters.js`) that lists, adds, edits and deletes the sensor's filters:
   each filter is shown as a table of its sectors (rho, theta and FL, initial and final), a malformed one as BERTA's
   error, and edited in the same table (owner's request, 2026-12-21: no file text, no summary). Saving rewrites the
   file without comments; the editor warns when the file has some (`comments` in the sensor list). On a SASSC sensor the dialog says the first change
   copies it into the project. A sensor and its filter are one choice: a ticked sensor whose filter disappears or
   turns malformed is unticked with a message. The map popup names the chosen filter, and the map draws the
   sectors of each ticked sensor's filter (owner's request, 2026-12-20) as grey hatched shapes with their levels in a
   tooltip.
   The sectors are drawn under the sensors, which would otherwise not get the mouse. An "Alcances y filtros" check box on
   the map hides the range circles and the sectors (kept in `localStorage`; owner's request, 2026-12-22).
3. **Chosen sensors and saved selections** ("Sensores y cálculo" tab, right): the ticked sensors as chips, each with
   an × that unticks it. They can be saved as a **named selection** ("drna centro" = paracuellos1, paracuellos2,
   alcolea, barajas, madrid). Selections are global, not per project: each project ticks the sensors of it that it
   has, and the panel says which it lacks. Choosing one in the "Selección" dropdown ticks exactly its sensors; with a
   selection in use, ticking or unticking shows "cambios sin guardar" with what was added and removed, and
   **Guardar cambios** writes them or **Cancelar** goes back to the last saved state. Sensors the project lacks are
   kept when saving. Switching to another selection with unsaved changes asks first; switching project keeps them.
   The selection in use is kept in `localStorage`. **A selection keeps each sensor's filter** (owner's decision,
   2026-12-20): using it ticks every sensor with its filter, and a sensor whose filter this project lacks (or has
   malformed) is not ticked, named in the panel ("falta el filtro …"): it is never calculated with no filter or
   another one. Changing a ticked sensor's filter is an unsaved change ("Filtro cambiado"). Chips show the filter
   (`alcolea · sur`). The ZIP is named after a selection only if the filters match too. Changes made in the sensor
   table (filters, ranges, renames, deletions, uploads) are handled as a new read of the project.
4. **New calculation** (same tab, under the chosen sensors): steps (min, max, step; default 0, 400, 10), multi-radar
   (`-2`), single-radar (`-1`), cone of silence (`-c`) and "Omitir leyenda" (`--no-legend`, ticked by default: owner's
   request, 2026-12-20; only enabled with `-2`, the only output with a legend) and "Nivel primero en el nombre"
   (`--level-first`, ticked by default: owner's decision, 2026-12-21; KML names start with the level, so Google Earth
   and KITE do not cut it off; the job list says "sin nivel primero" when off, old jobs included) check boxes, and the grouping of the single-radar output
   (by level or by sensor; only enabled with `-1`). The Calculate button queues the job for the ticked sensors.
5. **Selections** ("Selecciones" tab): every saved selection with its sensors, and Nueva (with the sensors ticked
   now), Usar (ticks them and goes to the first tab), Renombrar and Borrar.
6. **Jobs** ("Trabajos" tab; the tab shows how many are queued or running): list with state, progress bar, levels
   and sensors in progress (each with its filter, "alcolea (filtro sur)"), time left, and buttons to cancel, relaunch, download the ZIP, see the KMZ files and **Ver log** (every state;
   owner's request, 2026-12-21: BERTA's stderr in a modal, `log.js`, E> lines red and N> amber, "Actualizar" while
   the job is queued or running, "Descargar" as `berta-<id>.log.txt`), next
   to a preview map of its own ("ver en el mapa"). "Quitar del mapa" takes the KMZ off that map; the file stays in
   the job.

The **user manual** (`public/manual.html`, linked from the top bar) is in Spanish, like the interface texts: it is
for the users of the application, not for its developers. It names buttons and describes behaviour, so a change in
the interface must be carried over to it.

Libraries (copied into `public/vendor/`, with version and licence in `public/vendor/README.md`):

| Library | For |
|---|---|
| Bootstrap 5 | Layout, modals, alerts, progress bars. |
| Tabulator | Sensor table with filter, sort and selection. |
| Leaflet | Sensor map, with an offline base map (coastlines and borders in GeoJSON, since there is no access to internet tiles): Europe, North Africa and part of the Middle East. The coast is drawn as a line (owner's request, 2026-12-20), taken by `map.js` from the land's outline without the stretches cut by the box. It must cover all the real sensors: the Iberian Peninsula, the Balearic and Canary Islands, Madeira and the Azores (§10, phase 2). |
| JSZip + @tmcw/togeojson | Preview of a job's KMZ on the preview map of the jobs tab ("ver en el mapa" in the KMZ list). JSZip is loaded only when a preview is opened. |

The application's JavaScript is in ES modules (`public/js/*.js`): `app.js` (entry point), `api.js` (fetch),
`projects.js`, `sensors.js`, `selections.js` (chosen sensors and saved selections), `calculation.js`, `jobs.js`,
`dialog.js` (modals), `filters.js` (a sensor's filters dialog), `log.js` (a job's log), `map.js` (a Leaflet map on the offline base map), `preview.js` (KMZ preview: the
multi-radar result folder of a multi-radar KMZ, everything in a single-radar one; BERTA-INTERFACE §4). The chosen project is kept in
`localStorage`; the project and sensor lists are read again when the page comes back into view. Bootstrap, Tabulator and Leaflet are loaded as classic
scripts (globals).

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
| F | `-2` without `-1` writes no single-radar output: neither `output/MONO/` nor the `monoradar` folder of the multi-radar KMZ. Without `-1` or `-2`, single-radar is still BERTA's default. | So that the `-1` and `-2` check boxes mean what they say. Before, `-2` always wrote the single-radar output too. |

### 8.2 Done for berta-web, second round

Planned in BERTA's `BERTA-WEB-PLAN.md` (2026-12-16) and done from the BERTA side (PR #4, commit `21e6292`), with
checks W7–W10.

| # | Change | Reason |
|---|---|---|
| G | `-l` on an empty directory is not an error: `[]` with `--json`, exit 0. A missing directory is still an error. | Listing a new project with no sensors. |
| H | A calculation that finds no `.rdb` fails (`E>`, exit 255, nothing on stdout). Before, it printed `ERROR …` on stdout and exited 0. | A job must never look finished when nothing ran. |
| I | `--mono-layout level\|sensor\|both` (default `both`): single-radar files only in `MONO/<level>/`, only in `MONO/<sensor>/`, or both. | The grouping choice of each job. |
| J | When `x.rdb` (with a primary) and `x-psr.rdb` both give `x-psr`, the one from `x-psr.rdb` wins, with an `N>` warning, in `-l` and in the calculation. Before, one was dropped silently. | Users may name sensors `…-psr`. |

Since the same release, every log line carries a date and a level letter (`V>` is detail, shown with `-v`).

### 8.3 Done for berta-web, third round

Planned in BERTA's `BERTA-WEB-PLAN.md` (2026-12-20) and done from the BERTA side (PR #7, commit `c1bb1e2`), with
checks W11–W13. The 11-radar job that led to it (FL000–FL400, 4 processes) ran out of memory
after 6 minutes; now it takes 56 s.

| # | Change | Reason |
|---|---|---|
| K | `BERTA-MULTI <fl> <step> <steps>` with `--progress`: progress inside the multi-radar part of a level. | It is the longest part and had no markers: minutes without news at FL000. |
| L | `-j` hands out levels as processes become free, instead of fixing them at the start. | A slow level held back the others of its process: 10 levels waited behind FL000 while 3 processes were idle. |
| M | Gaps of under 1 m inside an azimuth's coverage are closed (BERTA owner's decision). | Rounding at sea level gave `sierraespuna` 266,649 rings at FL000, and 5 GB were not enough. Now 134, with 0.0035 % more area. |

### 8.4 Done for berta-web, fourth round

Planned in BERTA's `BERTA-WEB-PLAN.md` (2026-12-20) and done from the BERTA side (PR #8, commit `a5c5cc7`), with check
W14. Nothing is pending.

| # | Change | Reason |
|---|---|---|
| N | `--no-legend`: KMZ files without the colour legend. Without the option, as before. | The owner wants no legend by default (2026-12-20). |

### 8.5 Done for berta-web, fifth round

Done from the BERTA side (PR #9, commit `92fe9db`; plan for berta-web in BERTA's `docs/berta-web-filters-plan.md`,
PR #10), with checks W15 and W16. Nothing is pending.

| # | Change | Reason |
|---|---|---|
| O | Coverage filters: `<sensor>.filter[-<label>]` next to the `.rdb`, listed per sensor in `-l --json` (`filtros`, a malformed one with its error), and `-F` to calculate with them. | Removing sectors of a radar's coverage (ground range, azimuth, levels) the owner does not want counted. |

Since `02d864d` (PR #13; owner's decision, 2026-12-22) a filter's `rho` is a distance on the ground from the radar, the
same at every level; before, it was slant range from the antenna, and filters cut closer to the radar than they said.
Filter files, options and JSON did not change. The radar's own range stays slant.

### 8.6 Done for berta-web, sixth round

Done from the BERTA side (PR #11, commit `32b2080`; plan for berta-web in BERTA's `docs/berta-web-level-first-plan.md`),
with check W17; PR #12 (`0b78971`, check O10) makes an option with a value given twice an error. Nothing is pending.

| # | Change | Reason |
|---|---|---|
| P | `--level-first`: KML document names start with their level; multi-radar ones without `Multi N radares:`. | Long names were cut at the end in Google Earth and KITE, losing the level, the part that tells the files apart. |

## 9. Repository layout

```
berta-web/
├── berta/                BERTA git submodule (composer install inside)
├── config.php            (config.example.php in git)
├── public/               ← DocumentRoot
│   ├── index.html  manual.html (user manual, in Spanish)
│   ├── css/  js/  vendor/  geo/basemap.geojson  favicon.svg
│   └── api/  _bootstrap.php  config.php  projects.php  sensors.php  filters.php  jobs.php  download.php  selections.php
├── lib/                  autoload.php  App.php (wiring)  Config.php  Paths.php  Files.php (atomic writes)  Names.php
│                         Berta.php (calls to main.php)  Sensors.php  Queue.php  Worker.php  Projects.php
│                         Rdb.php (reads and changes one line of an .rdb)  Cleanup.php  Selections.php
│                         InvalidRequest.php (4xx)  BertaError.php
├── bin/                  berta-worker.php [--until-empty]  berta-web-cleanup.php  enqueue.php (command line)
├── tools/                make-basemap.php (builds geo/basemap.geojson from Natural Earth, once)
├── systemd/              berta-worker@.service  berta-web-cleanup.{service,timer}
├── tests/                run.php, helpers.php, test_*.php (lib/, worker, API, BERTA contract) on a temporary data/
├── docs/                 ARCHITECTURE.md  PLAN.md  BERTA-INTERFACE.md  INSTALL.md
└── data/                (in .gitignore)
```

## 10. Phases

0. **Changes in BERTA** (§8): A–J done.
1. **Queue and worker**: `lib/`, `bin/berta-worker.php` and `bin/enqueue.php` to test from the command line with no
   interface.
2. **Minimal interface with SASSC**: list and select sensors, launch, progress, cancel and download the ZIP.
3. **Projects**: create, rename, delete and reset; range change; rename and delete sensors.
4. **v2 screenings**: upload, validation and new sensor in the project.
5. **Improvements**: map with KMZ preview, cleanup by age, installation with systemd and nginx.

Tasks and acceptance criteria for each phase: [PLAN.md](PLAN.md).

## 11. Still to decide

Nothing at the moment.
