---
title: "Everything in English except the interface; users may name sensors '-psr'; BERTA changes go in BERTA's own plan"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 3, tokens: 342813 }
id: l-b3751c33
scope: repo
status: active
replaces: l-b0c2088a
src: agent
touches:
  - README.md
  - config.example.php
  - docs/ARCHITECTURE.md
  - docs/BERTA-INTERFACE.md
  - docs/INSTALL.md
  - docs/PLAN.md
  - lib/Config.php
  - "systemd/berta-worker@.service"
  - tests/test_files.php
---

## Decided (owner, 2026-12-16)
- English for documentation, code, identifiers, file and directory names, JSON keys and comments. Only interface
  texts are Spanish. BERTA's own names (its JSON keys, progress markers, sensores.txt) stay as BERTA has them.
- berta-web never changes BERTA; needed changes go in ../berta/BERTA-WEB-PLAN.md for the BERTA agent, and are marked
  pending here until a submodule update brings them. BERTA is kept at its latest master.
- No cache of the sensor list (150 real sensors list in 0.07 s). Production SASSC data is radar_db; tests use
  berta/spain.tsk because it is in git.
- Each job picks single-radar output by level or by sensor (--mono-layout).
- Users may name sensors ending in -psr. A project x-psr hides the primary of x.rdb; BERTA applies the same rule
  (x-psr.rdb wins, with an N> warning) since 21e6292.

## Watch out
- Since BERTA 21e6292 (PR #4) the earlier gaps are closed: an empty directory lists as [], a calculation with no .rdb
  fails with exit 255, --mono-layout exists, duplicate names resolve. Older notes saying otherwise are obsolete.
- A SIGTERM-cancelled BERTA still exits 255 like a failure: decide from the job's cancel file.

In the code: docs/ARCHITECTURE.md §4.1 and §8.2, docs/BERTA-INTERFACE.md §2 and §4, lib/Worker.php.
