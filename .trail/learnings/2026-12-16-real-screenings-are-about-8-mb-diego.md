---
title: "Real screenings are about 8 MB: PHP's default 2 MB upload limit is too small"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 4, tokens: 180882 }
id: l-43f61b6d
scope: repo
status: active
src: agent
touches:
  - public/api/sensors.php
---

## Watch out
- The v2 screening used in the tests (sesolles) is 8 MB. PHP's defaults (upload_max_filesize 2M, post_max_size 8M)
  reject it before berta-web sees it; over post_max_size PHP drops the whole body, so $_FILES is empty and only
  CONTENT_LENGTH tells it was a file that was too large.
- upload_max_filesize and post_max_size are per-directory settings: ini_set() cannot raise them, and php -S does
  not read .user.ini. Development passes -d upload_max_filesize=50M -d post_max_size=55M; production sets them in
  the PHP-FPM pool and client_max_body_size in nginx.
- api/config.php reports the smallest of upload_max_mb and PHP's two limits, so the page can refuse a large file
  before sending it.
- BERTA's -k message quotes the path it was given (PHP's temporary upload file): berta-web replaces it with the
  user's file name before showing it.

In the code: public/api/sensors.php (POST), public/api/config.php (iniBytes), tests/test_upload.php (server started
with -d), Projects::uploadScreening().
