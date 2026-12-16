---
title: "berta-web drives BERTA as a program; BERTA is kept at its latest master, and the contract was checked by running it"
author: Diego
date: 2026-12-15
branch: master
cost: { minutes: 7, tokens: 107276 }
id: l-3bd7e19b
scope: repo
status: active
replaces: l-afd6c035
src: agent
touches:
  - docs/BERTA-INTERFAZ.md
  - docs/PLAN.md
---

## Decided
- berta-web runs BERTA (git submodule in berta/, tracking branch master) as a program with proc_open and an argument
  array. It needs `--progress`, `-l --json`, `--cache-dir`, `-k F --rdb-dir DIR --json` (all in BERTA since ef2694a).
- The owner wants BERTA always at its latest version: update the submodule before each phase, read the new commits,
  and adapt the contract doc, the plan and the code in the same commit as the new submodule pointer.
- `-2` without `-1` now writes no single-radar output (BERTA W6). The earlier note saying otherwise is obsolete.
- Single-radar cache files carry 8 chars of the content fingerprint, so a project sensor that redefines a SASSC
  sensor under the same name keeps its own cache. A relative screening path is looked up next to the .rdb (also
  the symlink target) first, so job snapshots can symlink SASSC .rdb files.

## Watch out (checked by running BERTA ef2694a on 2026-12-15)
- `-l` on a directory with no .rdb prints "ERROR couldn't find any rdb inside …" on stdout and exits 0. Treat any
  stdout that is not a JSON array as an error. Asked the owner whether BERTA should exit non-zero instead.
- BERTA stopped by SIGTERM exits 255, the same as a failure: decide "cancelled" from the job's cancel file.
- Starting BERTA with `setsid` as the first element of the proc_open array gives pid == pgid, so SIGTERM to -pid
  stops the whole -j tree in under 1 s. From a bash background job, setsid forks and the pid is wrong.
- A finished job can have zero KMZ (e.g. -s 0): only MULTI/<set>/sensores.txt is written.
- verify_fixes.php rewrites tests/fix-status.md inside the submodule; restore it after running. X8 and R1 are OPEN
  outside the owner's own BERTA clone because the aspontes sensor and PREDICT GeoTIFFs are not in BERTA's git.

In the code: docs/BERTA-INTERFAZ.md §1 (update procedure), §2, §4; docs/PLAN.md phase 1 (lib/Berta.php, worker,
tests/test_contrato_berta.php); .gitmodules branch = master.
