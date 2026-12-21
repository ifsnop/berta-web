---
title: "A map marker hidden by a filter must be removed through its layer group, or it never comes back"
author: Diego
date: 2026-12-20
branch: master
cost: { minutes: 92, tokens: 1178168 }
id: l-1f0bdb9f
scope: repo
status: active
src: agent
touches:
  - public/js/sensors.js
  - public/js/app.js
  - public/js/preview.js
  - berta
  - docs/ARCHITECTURE.md
  - docs/BERTA-INTERFACE.md
  - docs/PLAN.md
  - public/css/app.css
  - public/geo/basemap.geojson
  - public/index.html
---

## Decided
- The sensor list and the sensor map are two tabs of the same card, under shared filters (the owner wanted a bigger map). The search text now applies to the map too: with the map alone on screen, a box that did nothing there would look broken.
- No filter or search text hides a ticked sensor, in the list or on the map (owner's decision, 2026-12-20).
- "Delete the KMZ" in the preview means taking it off the map; the job's file is never touched.
- Owner's request (2026-12-20): asking again for a calculation that is already done, with nothing changed, must not calculate it again. The existing job is the answer and the interface points it out.
- "Nothing changed" means the same project, sensors, levels and options, the same content of every sensor file and screening, and the same BERTA code. BERTA's version number is not enough: it stays the same over many commits.
- A job that is queued or running counts too; failed, cancelled and deleted ones do not. To force a repeat, the user deletes the job.
- The worker restarts itself (pcntl_exec, same PID and arguments) between jobs when berta-web's PHP code changes,
  and every job's log.txt starts with the exact BERTA command ("berta-web> ..."), so a missing option can be seen.

## Watch out
- Leaflet's marker.remove() takes the marker off the map but leaves it in its LayerGroup, so hasLayer() stays true and a filter that hid it never showed it again. Add and remove through the group. A count of sensors looked right all along; only looking at the map showed it.
- Tabs nested inside a page tab must be kept out of the code that writes the tab into the address.
- In the code: public/js/sensors.js (#showMarkers, #passes, #setUpTabs), public/js/app.js (setUpTabs), public/js/preview.js (clear).
- Any new option that changes the result must go into the job before the fingerprint is taken, or a stale result will be given as current.
- In the code: lib/Queue.php (enqueueOnce, fingerprint, sameJob), lib/Berta.php (codeFingerprint), tests/test_reuse.php. Queue::enqueue() still always queues; the tests use it.
- A worker from before this change has no self-restart: it must be restarted by hand once.
- Only lib/*.php and bin/*.php count (names, sizes, mtimes); BERTA runs as a new process per job, so its updates
  need no restart.

In the code: lib/Worker.php (codeVersion, loop, runJob), bin/berta-worker.php; tests/test_filters.php and
tests/test_worker.php check the log header.

## Tried and ruled out
- Looking for the bug in the form, the API or BERTA: a job chosen with a filter had `filters` in job.json and showed
  "(filtro sur)" in the list, yet BERTA got no -F, logged no "Filtro de" line and the KMZ was unfiltered. The cause
  was a worker started before the filters update: PHP keeps the classes a process loaded, so the old
  Berta::calculationArgs built the command without -F. The web (new code per request) accepted the filter.
- Relying on "systemctl restart berta-worker" in the update steps alone: it is easy to forget and fails silently.
