# How berta-web uses BERTA

berta-web does not import BERTA's code: it runs it as a program (`php berta/main.php …`) with `proc_open` and an
**array** of arguments (never a string for the shell). This document is the contract between the two. Everything in
it exists in BERTA since commit `02d864d` (PR #13, see §7).

## 1. BERTA inside the project

BERTA is a git submodule in `berta/`, pinned to a commit:

```
git clone --recurse-submodules https://github.com/ifsnop/berta-web.git
cd berta-web/berta && composer install --no-dev && cd ..
```

BERTA is kept at **the latest version** of its `master` branch (`.gitmodules` has `branch = master`). It is updated
before starting each phase or task, and whenever BERTA has changes:

```
git -C berta log --oneline -1                     # commit pinned now
git submodule update --remote berta               # fetches the latest of origin/master
git -C berta log --oneline <previous>..HEAD       # what changed: read all of it
(cd berta && composer install --no-dev)
(cd berta && php tests/verify_fixes.php --quick; git checkout -- tests/fix-status.md)
php tests/run.php                                 # includes tests/test_berta_contract.php (phase 1)
```

- If anything this document describes changes (options, markers, JSON, output files, exit codes), this document,
  the plan and berta-web's code are updated in the same commit as the new pointer. While a change asked
  for in BERTA's `BERTA-WEB-PLAN.md` has not landed, mark it *pending* here and in the plan.
- `verify_fixes.php` rewrites `tests/fix-status.md` inside the submodule: restore it so the submodule is not left
  modified.
- Outside the owner's own BERTA clone, X8 and R1 come out `OPEN` because they use the `aspontes` sensor and PREDICT
  references that are not in BERTA's repository (`spain.tsk/*` is in its `.gitignore`, and only 10 `.rdb` are
  versioned). That is not a fault of the version.
- Commit the new pointer in berta-web (`git add berta`), saying in the message from which commit to which.
- **berta-web never changes BERTA.** What it needs from BERTA is written in `BERTA-WEB-PLAN.md` at the root of the
  BERTA repository, and the agent that works on BERTA carries it out.

PHP requirements (the same for BERTA and berta-web): PHP ≥ 8.3 CLI with `zip` (KMZ), `mbstring`, `zlib`, `pcntl`
and `posix` (signals and JIT), OPcache recommended. Under PHP-FPM, `PHP_BINARY` is php-fpm: berta-web runs BERTA
with the CLI next to it (`Config::defaultPhp()`). BERTA restarts itself with the JIT on (`pcntl_exec`: same PID); `BERTA_JIT=0`
avoids it (useful for short calls such as `-l`).

## 2. Listing sensors: `-l --json`

```
php berta/main.php -l --json -d <directory>
```

`<directory>` holds `.rdb` files at depth 1 or 2 (e.g. `<dir>/radar_data.rbk/*.rdb` or `<dir>/*.rdb`). Output on
stdout, sorted by name:

```json
[
  {
    "nombre": "paracuellos1-psr",
    "identificador": "LEPA",
    "tipo": "primary/ModeS",
    "psr": true,
    "lat": 40.51, "lon": -3.46,
    "altitud_terreno_m": 706.0,
    "alcance_nm": 100,
    "cono_grados": 45,
    "rdb": "/…/radar_data.rbk/paracuellos1.rdb",
    "screening": "/…/radar_data.rbk/paracuellos1_EGM96_k.scr",
    "screening_existe": true,
    "screening_version": 2,
    "filtros": [
      {"nombre": "paracuellos1-psr.filter", "error": null,
       "sectores": [{"rho_ini_nm": 0, "rho_fin_nm": 300, "theta_ini": 100, "theta_fin": 140, "fl_ini": 0, "fl_fin": 400}]}
    ]
  }
]
```

- An `.rdb` whose `radarType` contains `primary` gives **two** sensors: `<name>` (secondary) and `<name>-psr`
  (primary), both from the same `.rdb`. `alcance_nm` and `cono_grados` are the ones the calculation uses: the
  primary's (`primaryMaximumRange`, `primaryConeOfSilence`) for `-psr` and the secondary's for the rest.
- The sensor name is the `.rdb` file name without extension. `.rdb` files starting with `%` are ignored.
- **Two `.rdb` giving the same name** (`x-psr.rdb`, and the primary of an `x.rdb`): the `.rdb` whose file name is the
  sensor name wins (`x-psr` comes from `x-psr.rdb`), in `-l` and in the calculation, with an `N>` line on stderr
  naming both files. The `.rdb` list is sorted, so the result never depends on directory order.
- `rdb` and `screening` are absolute if `-d` is (berta-web always passes absolute paths). `screening` is already
  resolved (§5). An empty `screening`, or one that points to a directory, gives `screening_existe: false` and
  `screening_version: null`.
- **A directory with no `.rdb`** lists as `[]`, exit 0 (without `--json`, one "no radars" line). A directory that
  does not exist is an error (`E>`, exit ≠ 0, nothing on stdout). berta-web still treats any stdout that is not a
  JSON array as an error.
- BERTA looks for the `.rdb` files with `find` without escaping the path: data paths **must not contain spaces**.
- **`filtros`**, in every sensor (`[]` without filters): the coverage filters BERTA found **next to the `.rdb`** for
  that sensor name, sorted by name. Each is `{nombre, error, sectores}`: `nombre` the file name, `error` null or the
  reason it cannot be used (`línea N: …`, with `sectores: []`). A filter file is `<sensor>.filter` or
  `<sensor>.filter-<label>`, label `[A-Za-z0-9_-]+`, one sector per line `rho_ini, rho_fin, theta_ini, theta_fin,
  fl_ini, fl_fin` (NM on the ground from the radar, unlike the radar's range, which is slant; degrees from true north,
  clockwise, wrapping through north when `theta_ini > theta_fin`; FL both included), `#` starting a comment (BERTA's `docs/filters.md`). The primary `x-psr` has its own filters
  (`x-psr.filter…`), even though it comes from `x.rdb`.
- **To check a filter before saving it**, berta-web lists a temporary directory holding a link to the `.rdb` and the
  filter, and reads that filter's `error` (`Projects::checkFilter`).
- Reading 150 real sensors takes 0.07 s: berta-web does not cache the list.
- Exit code 0 on success; ≠ 0 with the error on stderr (`E>`).

## 3. Uploading a screening: `-k F --rdb-dir DIR --json`

```
php berta/main.php -k /tmp/upload.scr --rdb-dir data/projects/<p>/sensors/ --json
```

- Checks the **whole** screening (version 2 header with `CentralAngle k_factor` and `HeightReference EGM96`, every
  azimuth and obstacle). A malformed or version 1 file ends with code ≠ 0, an `E>` message on stderr giving the
  record and the reason, and **writes nothing**.
- The sensor name comes from the `Site` field: lower case, spaces → `_`, any character outside `[a-z0-9_.-]` → `_`
  (e.g. `EXP_LE_SESOLLES` → `exp_le_sesolles`).
- Writes `<name>.scr` (a copy) and `<name>.rdb` into `DIR` (which must exist); the `.rdb` names the screening
  without a path (`screening: "<name>.scr"`). It atomically replaces any files with that name: **berta-web must
  ask for confirmation first** if the sensor already exists in the project. To learn the name before writing, run
  it first with `--rdb-dir` pointing to a temporary directory.
- The generated `.rdb` has `radarType: "ModeS"`, a 45° cone, secondary range = the screening's `Range`.
- stdout (with `--json`) holds only the JSON; the "Generado fichero" message goes to stderr:

```json
{"nombre": "exp_le_sesolles", "site": "EXP_LE_SESOLLES", "rdb": "…/exp_le_sesolles.rdb",
 "screening": "…/exp_le_sesolles.scr", "lat": 41.77, "lon": 2.43, "altitud_terreno_m": 1661.2,
 "altura_torre_m": 35, "alcance_nm": 250, "k_factor": 1.333333, "acimuts": 720}
```

## 4. Calculating: `--progress`

```
setsid php berta/main.php -r "barajas paracuellos1" -s 0,400,10 [-1] [-2] [-c] [-F "barajas.filter-sur …"] [--level-first] \
    [--no-legend] \
    --mono-layout level -j auto \
    -d <job>/input -O <job>/output --cache-dir data/cache --progress
```

| Option | Use in berta-web |
|---|---|
| `-r "s1 s2 …"` | The chosen sensors, separated by spaces, in **one** argument. |
| `-s min,max,step` | Flight levels. Default `0,400,10` (41 levels). A single level: `-s 100`. |
| `-1` | Single-radar: a KMZ per sensor and level in `output/MONO/`, and a `monoradar` folder in each multi-radar KMZ. |
| `-2` | Multi-radar: a KMZ per level in `output/MULTI/<set>/`. With a single sensor there is no multi-radar. **`-2` without `-1` writes nothing of the single-radar output** (its coverages are still computed, since they are the multi-radar's input). Without `-1` or `-2`, BERTA does single-radar. berta-web always passes the options explicitly. |
| `-c` | Subtracts the cone of silence. |
| `--mono-layout level\|sensor` | The job's grouping: single-radar files only in `MONO/<level>/` or only in `MONO/<sensor>/` (BERTA's default, `both`, writes both). Accepted without effect with `-2` alone. An unknown value fails with `E>`. berta-web always passes it. |
| `--no-legend` | Multi-radar KMZ files without the colour legend. berta-web passes it unless the job asks for the legend. Accepted without effect without `-2`. It does not change the cache. |
| `-F "f1 f2 …"` | The job's filters, one per sensor at most, by file name, in **one** argument; left out when there are none (an empty `-F` is an error). Each must be a usable filter of a sensor in `-r` found next to its `.rdb`; an unknown, repeated, foreign or malformed one fails with `E>` (listing the filters there are) before anything is written. The filter name is written in the KML; the cache keeps unfiltered coverages, so a filter does not invalidate it. |
| `--level-first` | Every KML document name starts with its level (`FL100 · barajas · cono`, `FL000 · <set> · …`; the minimum altitude map `FL010–400 · altitud mínima ≥1 · <set>`), and multi-radar names lose `Multi N radares:`, so Google Earth and KITE, which cut long names at the end, keep the level. File and folder names, cache and markers do not change. berta-web passes it unless the job turns it off (`level_first`, true by default). |
| `-j auto` | Always. BERTA decides how many processes from cores and memory. |
| `-d` | The job's input snapshot (holds `radar_data.rbk/`). |
| `-O` | The job's output. |
| `--cache-dir` | Cache shared by all jobs (`data/cache`). |
| `--progress` | Progress markers on stdout. |

**stdout with `--progress`** holds only these lines (nothing else):

| Line | When |
|---|---|
| `BERTA-NIVELES <levels> <processes>` | The first one, when the calculation starts. |
| `BERTA-TRABAJANDO <fl>` | A level starts. |
| `BERTA-TRABAJANDO <fl> <sensor>` | A sensor of that level starts. |
| `BERTA-MULTI <fl> <step> <steps>` | The multi-radar part of a level advances. It comes after the level's last sensor and only with multi-radar. |
| `BERTA-NIVEL-TERMINADO <fl>` | A level ends. |

- With `-j N`, levels are spread over N processes and their markers interleave: several levels can be "in
  progress" at once. Progress is `finished / levels`. The levels in progress are those started and not finished.
- After the last `BERTA-NIVEL-TERMINADO` there may be work without markers: `--min-altitude` (berta-web does not
  use it) and the final summary. The job has finished when the process exits.
- `BERTA-MULTI` goes from step 0 to `steps` (twice the radars with coverage at that level) and never goes back or
  repeats a step, but it can skip some (straight to half when the result is cached). A level that fewer than two
  radars reach has none. The multi-radar part is the longest of a level.
- With `-j`, a process gets its next level when it finishes one, so a slow level holds back only itself. Levels do
  not finish in order.
- If the stdout reader goes away, BERTA ends at the next marker (it leaves no orphan processes computing).
- **stderr** is the log, one line per message: `YYYY-MM-DD HH:MM:SS.mmm X> text` (with `-j`, also `[k/n]`) with X =
  `E` (error), `N` (warning), `I` (information), `V` (detail, only with `-v`) or `D` (debug, `-vv`). Every line has
  the date and the letter. It is saved as is in `log.txt`. **It is not parsed** to
  decide anything (the text can change). It is only shown: for example, the `E>` lines if the job fails. With `-j`, the last
  one of the processes (`[k/n]`) and the coordinator's first one, because its last one only lists the unfinished levels.
- **Exit code**: 0 if all goes well; ≠ 0 if it fails (with `-j`, BERTA stops the other processes and says which
  levels are missing). An input directory with no `.rdb` fails too (exit 255, `E>`, empty stdout).
- **Cancel**: SIGTERM to BERTA's process group. With `-j`, BERTA stops its processes, writes
  `E> Interrumpido (señal 15), procesos parados` and exits with code **255**, the same as an error: berta-web knows
  it was a cancellation because it asked for it (the `cancel` file). Checked: it stops in under 1 s.
- **Process group**: start BERTA with `setsid` as the first element of the `proc_open` array. The child of
  `proc_open` is not a group leader, so `setsid` does not fork, and the PID from `proc_get_status()` is the
  group's: SIGTERM to `-pid`. (From a bash background job `setsid` does fork, and that PID is not the group.)
- **A level without coverage produces no file** (above the range, or below the radar). It is normal for levels to
  be missing from `output/`, and even for there to be no KMZ at all (`-s 0`): `MULTI/<set>/sensores.txt` is
  written anyway.

### Output files

```
output/MONO/<level>/<sensor>-FL<nnn>.kmz        a KMZ per sensor and level (--mono-layout level)
output/MONO/<sensor>/<sensor>-FL<nnn>.kmz       the same, grouped by sensor (--mono-layout sensor)
output/MULTI/<set>/<nnn>.kmz                    multi-radar of each level, with a colour legend unless --no-legend
output/MULTI/<set>/sensores.txt                 sensors of the set
```

`<nnn>` is the level with three digits (`FL000`, `FL100`). `<set>` is a short name made from the sensors
(`baras_para1`). The single-radar output is only in the layout the job asked for. For the download ZIP, walk `output/` and
add every `.kmz` with its relative path.

**Inside a KMZ** (what the map preview relies on; seen in `21e6292`): one `.kml` and, in a multi-radar KMZ without `--no-legend`, the legend
`leyenda.png` (a `ScreenOverlay`). Every `Placemark` has `<visibility>0</visibility>` (Google Earth opens them
unticked), so visibility does not tell what to draw. A single-radar KMZ has one placemark at `Document` level. A
multi-radar KMZ has the same coverage broken down in top-level folders (`monoradar`, `unica`, `multiradar-directa`,
`multiradar-inversa`, `multiradar-union`); the result is `multiradar-union`, one placemark per number of radars
(`1-140`: covered by at least one, `2-140`: by at least two…). The preview draws that folder when there is one and
everything otherwise, so a renamed folder only makes it draw overlapping layers, not fail.

Sizes seen (10 real sensors, `-s 0,400,10 -1 -2`, cold cache, 45 s on 4 cores): `output/` 50 MB (MULTI 40 MB,
since each multi-radar KMZ carries the single-radar folder with `-1`), cache 57 MB.

## 5. Resolving the screening of an `.rdb`

The `screening:` line of an `.rdb` can be absolute or relative. A relative path is looked up in this order:

1. next to the `.rdb` (in its directory and, if the `.rdb` is a symbolic link, in the real file's);
2. from the current directory (how the SASSC sample files were written: `./spain.tsk/radar_data.rbk/x.scr`);
3. by its file name next to the `.rdb` (in the same two directories).

Consequences for berta-web:

- **SASSC sensor in a job**: a symbolic link to its `.rdb` is enough. The screening is found next to the real
  `.rdb` (step 3), whatever the current directory, or through its absolute path (the real data, `radar_db`, uses
  absolute paths to `screenings_*/`).
- **Uploaded project sensor**: `<name>.rdb` with `screening: "<name>.scr"` and the `.scr` beside it. In the job's
  snapshot the `.rdb` is copied and the `.scr` hard-linked.
- **SASSC sensor with its range changed in a project**: the project's `<name>.rdb` names the SASSC screening by its
  absolute path (the resolved `screening` of `-l --json`); the screening is not copied, neither into the project
  nor into the job's snapshot. BERTA reads it in place (an absolute path is used as it is).
- **Filters are not resolved like a screening**: BERTA looks for them only in the directory of the `.rdb` it was
  given, **not** next to the real file of a linked `.rdb`. So the job's snapshot holds a **copy** of each chosen
  filter next to the `.rdb` (or its link) in `input/radar_data.rbk/`, which also keeps the job from changing if the
  filter is edited while the job waits. A SASSC sensor that gets a filter in a project is copied into it (its `.rdb`
  and every filter of that `.rdb`'s sensors, `x.filter*` and `x-psr.filter*`), as when its range changes.
- **The job's fingerprint** (`Queue::fingerprint`) includes each chosen filter's name and content: the same request
  with another filter, or the same filter edited, is calculated again.

## 6. Cache

- The single-radar cache of each sensor and level carries the fingerprint of its data in its name
  (`<cache>/<sensor>/<sensor>-FL100-1a2b3c4d.json.gz`). The fingerprint is the sha1 of the **content** of the `.rdb`
  and the `.scr` (plus cone and version), not of their path. Therefore:
  - an unmodified SASSC sensor reuses the same cache in every project and job;
  - a project sensor with the same name as a SASSC one (another range or another screening) has its own cache, and
    they do not overwrite each other;
  - **a copied `.rdb` must keep its content byte for byte** to reuse the cache. The `.rdb` is not rewritten when
    making the snapshot.
- The multi-radar cache is kept in `<cache>/multi/` with a key of its inputs (`<xx>/<sha1>.ser.gz`).
- Both are gzip-compressed since `64f5e9c`. The `.json` and `.ser` files of earlier versions are no longer read; the
  cleanup removes them with the oldest files, or they can be deleted by hand.
- The cache grows without limit: berta-web's cleanup must watch its size (deleting the oldest files by access or
  modification time is safe: it only costs recomputing).

## 7. BERTA version required

`--progress`, `--json`, `--cache-dir`, `--rdb-dir`, the screening resolution next to the `.rdb` and `-2` without
single-radar output are in BERTA since commit `ef2694a` (PR #3; checks W1–W6 of `tests/verify_fixes.php`). The empty
listing, the failing calculation with no `.rdb`, `--mono-layout` and the `x-psr` rule are in BERTA since `21e6292`
(PR #4; checks W7–W10). That is the minimum version; the submodule always follows the latest of `master` (§1).
Since `c6ea870` (PR #5), running out of memory gives an `E>` line with the cause, PHP errors go to stderr instead of
stdout, and `BERTA_MEMORY_LIMIT` overrides the 5 GB limit per process. Since `c1bb1e2` (PR #6 and #7): compressed
caches, `BERTA-MULTI`, levels handed out on demand, and gaps of under 1 m closed (checks O14, W11–W13).
Since `a5c5cc7` (PR #8): `--no-legend` (check W14). Since `a8d987e` (PR #9 and #10): coverage filters, `filtros` in
`-l --json` and `-F` (checks W15, W16).
Since `7d60f93` (PR #11 and #12): `--level-first` (check W17), and an option with a value given twice stops the run
with an error (check O10; unknown options were already errors): berta-web never repeats one (`tests/test_queue.php`).
Since `02d864d` (PR #13): a filter's `rho` is ground distance, not slant range (check W16). Jobs calculated with a
filter before it are not reused, since the job's fingerprint includes BERTA's code.
Last review of the contract: `02d864d` (2026-12-22), checked by running BERTA. Quick check:

```
php berta/main.php -h | grep -- --mono-layout
```
