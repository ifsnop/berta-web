---
title: "Screenings are never copied into a project: only the radar definition is the user's to change"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 2, tokens: 35806 }
id: l-fd7415db
scope: repo
status: active
src: agent
---

## Decided (owner, 2026-12-16)
- A screening is not something the user modifies, unlike an .rdb. Changing the range of a SASSC sensor copies only
  its .rdb into the project; the copy's screening line names the SASSC screening by its absolute path (BERTA's
  resolved "screening" from -l --json), and the job snapshot does not copy it either: BERTA reads it in place.
- Only an uploaded screening is the project's own (sensors/<base>.scr next to its .rdb): renaming or deleting that
  sensor renames or deletes its .scr. A SASSC screening is never renamed, linked or deleted.

## Tried and ruled out
- Copying the SASSC .scr into the project next to the .rdb (the first version of phase 3): duplicated 8 MB files
  per project and suggested screenings were project data.

## Watch out
- In radar_db the screening lines are already absolute, so the copied .rdb differs from SASSC's only in the range
  line; in the berta/spain.tsk sample they are relative ("./spain.tsk/…") and the screening line changes too.
- Whether a screening is the project's own is decided by its location (inside sensors/), not by project.json.

In the code: Projects::setRange, ::renameSensor, ::deleteSensor, ::ownScreening; Queue::snapshot.
