# berta-web

Web interface over [BERTA](https://github.com/ifsnop/berta) to compute single- and multi-radar coverages from
SASSC/PREDICT radar definitions and screenings, and download collections of KMZ files.

- List and select sensors (table and map).
- Single- and multi-radar coverages by flight level (by default FL000 to FL400 every 10), in a job queue with live
  progress, downloadable as a ZIP grouped by level or by sensor.
- Named projects: change a sensor's range or upload version 2 screenings without touching the SASSC data, and go
  back to the SASSC data at any time.
- No database and no build step: PHP, JavaScript ES modules and files on disk.

**Status**: architecture validated; BERTA changes done, with three more pending on the BERTA side. The application
is not implemented yet ([plan](docs/PLAN.md)).

## Documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Work plan](docs/PLAN.md)
- [How berta-web uses BERTA](docs/BERTA-INTERFACE.md)

## Installation (development)

```
git clone --recurse-submodules https://github.com/ifsnop/berta-web.git
cd berta-web
(cd berta && composer install --no-dev)
```

Requires PHP ≥ 8.3 with the `zip`, `pcntl` and `posix` extensions.

## Licence

[GPL-3.0](LICENSE), like BERTA.
