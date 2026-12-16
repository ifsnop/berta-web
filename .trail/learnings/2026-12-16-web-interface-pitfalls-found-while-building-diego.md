---
title: Web interface pitfalls found while building phases 1 and 2
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 21, tokens: 261226 }
id: l-1b45d3e2
scope: repo
status: active
src: agent
touches:
  - docs/ARCHITECTURE.md
  - docs/PLAN.md
  - public/api/_bootstrap.php
  - public/api/download.php
  - public/api/jobs.php
  - public/api/sensors.php
  - public/css/app.css
  - public/favicon.svg
  - public/geo/basemap.geojson
  - public/index.html
---

## Tried and ruled out
- Tabulator's selectableRowsRangeMode 'click': a plain click selects only that row, so picking a second sensor dropped
  the first. The default mode (each click toggles) is what multi-sensor selection needs.

## Watch out
- Job ids need sub-second order: with only seconds plus a random suffix, two jobs queued in the same second ran in
  random order. Ids carry microseconds and always increase within a process.
- PHP's '$' in a regex also matches before a trailing newline: name patterns use /D, otherwise "a\n" passes and ends
  up in a path.
- With nothing queued or running, the page polls every 30 s: a job queued by someone else shows up late. The form
  refreshes the list itself after queuing.
- After kill -9 of the worker its job still says running; recovery is keyed on worker_pid, not on BERTA's pid, so a
  second worker never steals a live job.
- Testing the UI: Playwright is not in this repo; a headless run used playwright-core from another local project and
  the Chromium in ~/.cache/ms-playwright.

In the code: public/js/sensors.js (table options), Files::jobId(), Names::PATTERN, public/js/jobs.js (IDLE_POLL_MS),
Worker::recover().
