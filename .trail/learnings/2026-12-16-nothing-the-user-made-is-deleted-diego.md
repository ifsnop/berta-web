---
title: "Nothing the user made is deleted without confirmation, however old"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 3, tokens: 266514 }
id: l-3696fc1e
scope: repo
status: active
src: agent
touches:
  - lib/Cleanup.php
  - public/js/jobs.js
  - config.example.php
---

## Decided (owner, 2026-12-16)
- Results older than 30 days are not deleted automatically. The daily cleanup only deletes what is not user data:
  BERTA's cache above its limit (it only costs recomputing) and temporary leftovers older than a day.
- Ended jobs older than old_job_days (30) are offered for deletion in a notice at the top of the job list.
  "Revisar y borrar…" shows the exact list, and only that list is deleted after the user confirms. The cleanup
  script only reports them in its log.
- Projects are never deleted except by the user with "Borrar" and its confirmation.

## Tried and ruled out
- Automatic deletion of ended jobs after retention_days (the first version of phase 5). The setting was renamed
  old_job_days so the name no longer suggests automatic deletion.

In the code: lib/Cleanup.php (oldJobs), public/js/jobs.js (#oldNotice, #deleteOld), config.example.php.
