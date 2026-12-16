# berta-web

Web interface over [BERTA](https://github.com/ifsnop/berta) to compute single- and multi-radar coverages from
SASSC/PREDICT radar definitions and screenings, and download collections of KMZ files.

- List and select sensors (table and map).
- Single- and multi-radar coverages by flight level (by default FL000 to FL400 every 10), in a job queue with live
  progress, downloadable as a ZIP grouped by level or by sensor.
- Named projects: change a sensor's range or upload version 2 screenings without touching the SASSC data, and go
  back to the SASSC data at any time.
- No database and no build step: PHP, JavaScript ES modules and files on disk.

**Status**: all five phases are done: 1 (queue and worker), 2 (interface with the SASSC sensors), 3 (projects: ranges, renames,
reset), 4 (screening uploads) and 5 (KMZ preview on the map, daily cleanup, installation) ([plan](docs/PLAN.md)).

## Documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Work plan](docs/PLAN.md)
- [How berta-web uses BERTA](docs/BERTA-INTERFACE.md)
- [Installation on a server](docs/INSTALL.md)

## Installation (development)

```
git clone --recurse-submodules https://github.com/ifsnop/berta-web.git
cd berta-web
(cd berta && composer install --no-dev)
```

Requires PHP ≥ 8.3 with the `zip`, `mbstring`, `zlib`, `pcntl` and `posix` extensions. Then:

```
cp config.example.php config.php        # set 'sassc'
php bin/berta-worker.php &
php -d upload_max_filesize=50M -d post_max_size=55M -S 127.0.0.1:8080 -t public
```

For a server (nginx, PHP-FPM, systemd), see [docs/INSTALL.md](docs/INSTALL.md).

## Licence

[GPL-3.0](LICENSE), like BERTA.
