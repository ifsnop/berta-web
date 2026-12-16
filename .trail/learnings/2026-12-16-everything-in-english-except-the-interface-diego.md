---
title: "Everything in English except the interface; users may name sensors '-psr'; BERTA changes go in BERTA's own plan"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 6, tokens: 50138 }
id: l-b0c2088a
scope: repo
status: active
replaces: l-35ae0ef6
src: agent
touches:
  - CLAUDE.md
  - README.md
  - docs/ARCHITECTURE.md
  - docs/BERTA-INTERFACE.md
  - docs/PLAN.md
---

## Decided (owner, 2026-12-16)
- English for documentation, code, identifiers, file and directory names, JSON keys and comments. Only interface
  texts are Spanish. BERTA's own names (its JSON keys, progress markers, sensores.txt) stay as BERTA has them.
- berta-web never changes BERTA; needed changes go in ../berta/BERTA-WEB-PLAN.md for the BERTA agent, and are marked
  pending here until a submodule update brings them. BERTA is kept at its latest master.
- No cache of the sensor list (150 real sensors list in 0.07 s). Production SASSC data is radar_db; tests use
  berta/spain.tsk because it is in git.
- Each job picks single-radar output by level or by sensor; listing an empty directory should give [].
- Users may name sensors ending in -psr. A project x-psr hides the primary of x.rdb (project wins by name).

## Watch out
- BERTA silently keeps only one of two .rdb that give the same sensor name (x-psr.rdb and the primary of x.rdb),
  depending on file order, in -l and in the calculation (checked on ef2694a). Until BERTA fixes it (plan item J),
  refuse a job whose snapshot would hold both.
- Until plan items G–I land: -l on an empty dir prints "ERROR" on stdout with exit 0; a calculation with no .rdb
  also exits 0; BERTA writes both single-radar layouts.

In the code: docs/ARCHITECTURE.md §4.1 and §8.2 (G–J = BERTA-WEB-PLAN §1–§4), docs/PLAN.md phase 0 table and
conventions, docs/BERTA-INTERFACE.md §2.
