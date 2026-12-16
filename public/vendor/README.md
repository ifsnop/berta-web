# Third-party libraries

Copied by hand from their official npm packages (no npm in this repository), so the application needs no internet
access at run time. Each package's checksum was checked against the npm registry's `dist.integrity` before copying.
Source-map comments were removed (the `.map` files are not copied).

| Library | Version | Files | Source | Licence |
|---|---|---|---|---|
| Bootstrap | 5.3.9 | `css/bootstrap.min.css`, `js/bootstrap.bundle.min.js` | https://registry.npmjs.org/bootstrap/-/bootstrap-5.3.9.tgz (`dist/`) | MIT (`bootstrap-5.3.9/LICENSE`) |
| Tabulator | 6.7.1 | `css/tabulator_bootstrap5.min.css`, `js/tabulator.min.js` | https://registry.npmjs.org/tabulator-tables/-/tabulator-tables-6.7.1.tgz (`dist/`) | MIT (`tabulator-6.7.1/LICENSE`) |
| Leaflet | 1.9.4 | `leaflet.css`, `leaflet.js`, `images/` | https://registry.npmjs.org/leaflet/-/leaflet-1.9.4.tgz (`dist/`) | BSD-2-Clause (`leaflet-1.9.4/LICENSE`) |

## Base map

`public/geo/basemap.geojson`: land and land borders from [Natural Earth](https://www.naturalearthdata.com/) 1:50m
(public domain), version 5.2.0, taken as GeoJSON from https://github.com/nvkelso/natural-earth-vector (`geojson/
ne_50m_land.geojson`, `geojson/ne_50m_admin_0_boundary_lines_land.geojson`). Clipped to 32° W – 14° E, 22° N – 48° N
(every real sensor and its range circle: Iberian Peninsula, Balearic and Canary Islands, Madeira, the Azores) and
rounded to 0.001° with `php tools/make-basemap.php`.
