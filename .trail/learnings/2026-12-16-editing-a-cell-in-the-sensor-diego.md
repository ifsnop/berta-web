---
title: Editing a cell in the sensor table must not change the row selection
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 12, tokens: 170016 }
id: l-3bf27f89
scope: repo
status: active
src: agent
touches:
  - lib/Rdb.php
  - lib/Sensors.php
  - lib/Projects.php
  - tests/test_projects.php
  - public/js/sensors.js
---

## Tried and ruled out
- Tabulator's default edit trigger (focus): one click on the range cell both selects the row and opens the editor,
  so editing a range silently added that sensor to the calculation.
- Relying on a double click toggling the selection twice (net zero): Tabulator does not toggle on the second click,
  the row ends up selected.

## Decided
- The range opens its editor on a double click only (editTriggerEvent 'dblclick'), and clicks on an editable range
  cell are stopped in the capture phase on the table's container before Tabulator sees them. Rename and delete
  buttons stop their own click. The browser test checks the selection is unchanged after a click and a double click.
- After a sensor rename the selection follows the new name: keeping the old name would select the SASSC sensor that
  shows again, with another range.

## Watch out
- With layout fitColumns, showing or hiding a column (the actions column appears in projects) does not lay the
  columns out again: call table.redraw(true), or the last columns fall outside the table.

In the code: public/js/sensors.js (#createTable, load(), #rename).
