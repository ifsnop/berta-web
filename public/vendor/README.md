# Third-party libraries

Copied by hand from their official npm packages (no npm in this repository), so the application needs no internet
access at run time. Each package's checksum was checked against the npm registry's `dist.integrity` before copying.
Source-map comments were removed (the `.map` files are not copied).

| Library | Version | Files | Source | Licence |
|---|---|---|---|---|
| Bootstrap | 5.3.9 | `css/bootstrap.min.css`, `js/bootstrap.bundle.min.js` | https://registry.npmjs.org/bootstrap/-/bootstrap-5.3.9.tgz (`dist/`) | MIT (`bootstrap-5.3.9/LICENSE`) |
| Tabulator | 6.7.1 | `css/tabulator_bootstrap5.min.css`, `js/tabulator.min.js` | https://registry.npmjs.org/tabulator-tables/-/tabulator-tables-6.7.1.tgz (`dist/`) | MIT (`tabulator-6.7.1/LICENSE`) |
| JSZip | 3.10.2 | `jszip.min.js` (loaded only when a KMZ preview is opened) | https://registry.npmjs.org/jszip/-/jszip-3.10.2.tgz (`dist/`) | MIT, dual-licensed with GPL-3.0 (`jszip-3.10.2/LICENSE.markdown`); used under MIT |
| @tmcw/togeojson | 7.1.4 | `togeojson.es.js` (the package's `dist/togeojson.es.mjs`, renamed so every server sends it as JavaScript) | https://registry.npmjs.org/@tmcw/togeojson/-/togeojson-7.1.4.tgz | BSD-2-Clause (`togeojson-7.1.4/LICENSE`) |
| Leaflet | 1.9.4 | `leaflet.css`, `leaflet.js`, `images/` | https://registry.npmjs.org/leaflet/-/leaflet-1.9.4.tgz (`dist/`) | BSD-2-Clause (`leaflet-1.9.4/LICENSE`) |

## Base map

`public/geo/basemap.geojson`: land, land borders and internal boundaries (Spain: autonomous communities and
provinces; Portugal: regions and districts) from [Natural Earth](https://www.naturalearthdata.com/) 1:10m (public
domain), version 5.2.0, taken as GeoJSON from https://github.com/nvkelso/natural-earth-vector (`geojson/
ne_10m_land.geojson`, `geojson/ne_10m_admin_0_boundary_lines_land.geojson`,
`geojson/ne_10m_admin_1_states_provinces_lines.geojson`). Province lines only exist at 1:10m, and the land is 1:10m
too so they meet the coast. Clipped to 32° W – 45° E, 15° N – 72° N (Europe, North Africa and part of the Middle East;
every real sensor and its range circle: Iberian Peninsula, Balearic and Canary Islands, Madeira, the Azores), without the internal lines that are not between two
provinces (across the sea, coast stubs), and rounded to 0.001° with `php tools/make-basemap.php` (about 1.7 MB).
