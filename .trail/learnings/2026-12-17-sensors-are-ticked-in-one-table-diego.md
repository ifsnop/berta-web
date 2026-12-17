---
title: "Sensors are ticked in one table; named selections are saved globally, edits saved or cancelled"
author: Diego
date: 2026-12-17
branch: master
cost: { minutes: 12, tokens: 132161 }
id: l-ab2c8bbf
scope: repo
status: active
replaces: l-c4741000
src: agent
touches:
  - public/js/sensors.js
  - public/js/app.js
  - public/js/dialog.js
---

## Tried and ruled out
- Two lists, "Seleccionados" above "Disponibles", with a click moving a row between them (2026-12-17): the owner
  found it not practical and it was dropped the same day. The table with a check box per row is back, and the
  ticked sensors show as chips with an × under "Sensores elegidos".

## Decided
- Named selections ("drna centro") are global, not per project: each project ticks the ones it has. Saving from a
  project keeps the selection's sensors that project lacks, so a selection is never trimmed by the project in use.
- Edits to a selection in use are explicit: "Guardar cambios" or "Cancelar" (back to the last saved state). Switching
  selection with unsaved changes asks; switching project keeps them.
- One file per selection with a random id (data/selections/<id>.json): names are free text, and two people editing
  different selections never overwrite each other.

## Watch out
- A Tabulator table built while its Bootstrap tab is hidden draws no rows: it is redrawn on the tab's shown.bs.tab.
  Leaflet maps in hidden tabs need invalidateSize (a ResizeObserver in map.js) and a fit deferred until they have a size.
- Clicking a modal's submit while it is still closing ran a native form submit and reloaded the page: the dialog form
  now always prevents the native submit.
- Browser tests: the cached playwright needs Node 20 and this machine has Node 18. What worked: php -S with a router
  that injects a test module into index.html and logs each step to a file, then chrome-headless-shell with
  --dump-dom --virtual-time-budget; BERTA_WEB_CONFIG pointing at a scratch data directory.

In the code: public/js/selections.js, Selections (lib), SensorPicker.setSelected(), map.js fitWhenVisible().
