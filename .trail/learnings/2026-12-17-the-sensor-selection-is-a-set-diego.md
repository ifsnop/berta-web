---
title: "The sensor selection is a set of names shown in its own list, not Tabulator row selection"
author: Diego
date: 2026-12-17
branch: master
cost: { minutes: 1, tokens: 1921 }
id: l-c4741000
scope: repo
status: active
src: agent
touches:
  - public/js/sensors.js
  - public/index.html
  - public/css/app.css
---

## Decided
- The owner asked (2026-12-17) for the chosen sensors to sit in their own list, "Seleccionados", above
  "Disponibles", instead of being listed in the calculation form. The selection is now a Set of names in
  SensorPicker; neither Tabulator table uses selectableRows. A click on a row (or its + / ✕ button) moves the
  sensor to the other list, so the old pitfall with selectableRowsRangeMode 'click' (a click dropped the first
  sensor) no longer applies: nothing ever deselects another sensor.
- Still holds from the earlier learning: a click on an editable range must not move the row. The range editor opens
  on a double click only, and clicks on .cell-editable are stopped in the capture phase on #sensor-lists, the
  container of both tables. Checked in a browser in both lists: one click and a double click leave the selection
  unchanged and the editor opens.
- A v2 screening dropped anywhere on the sensors card is uploaded to the project and selected; in SASSC the drop
  is refused with a message, since screenings always go into a project.

## Watch out
- Browser tests: the cached playwright (in ~/.npm/_npx) needs Node 20 and this machine has Node 18, so it fails to
  start. What worked: php -S with a router script that serves index.html with an extra <script type="module">
  injected, which drives the page through DOM events and writes its results into a <pre>; then
  chrome-headless-shell (~/.cache/ms-playwright) with --dump-dom --virtual-time-budget. Run the server with
  BERTA_WEB_CONFIG pointing at a scratch data directory: the default config writes data/ inside the repo.
- Tabulator renders only the visible rows: a test looking for a row by name further down the list will not find
  it in the DOM.

In the code: public/js/sensors.js (#setSelection, #createSelectedTable, #moveColumn, #setUpDrop).
