---
title: Sensor filters by kind and usage never hide a selected sensor
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 5, tokens: 300971 }
id: l-50809eba
scope: repo
status: active
src: agent
touches:
  - lib/Sensors.php
  - public/js/sensors.js
  - public/index.html
---

## Decided (owner, 2026-12-16)
- The sensor table and map filter by kind (Primario, Secundario, Modo S) and usage (Civil, Militar, Otros). A
  selected sensor is never hidden by them: turning its kind off keeps it, deselecting it then hides it.

## Watch out
- BERTA's tipo is the .rdb's radarType, shared by x and its primary x-psr ("primary/ModeS" for both): the kind must
  also look at psr. A primary-only .rdb ("primary") lists a non-psr sensor too; it counts as primary. ADS-B and WAM
  .rdb say ModeS.
- BERTA's -l --json has no usage; berta-web reads the .rdb's usage line (0.03 s for 150 sensors). Values in the real
  data: civil en-route, civil approach, civil, military, simulated. The sample in berta/spain.tsk differs from
  radar_db (barajas is secondary and "civil" there).
- Tabulator's header "select all" selected every row, hidden ones too (also with the text filter); it needs
  titleFormatterParams rowRange 'active'.
- In browser tests, a row far down the table is not in the DOM (Tabulator renders only what fits): look it up
  through the text filter, not by counting rows.

In the code: lib/Sensors.php (kind, usageGroup, usage), public/js/sensors.js (#setUpFilters, #applyFilters,
#showMarkers), public/index.html (#sensor-filters).
