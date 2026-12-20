<?php
// Builds the offline base map (public/geo/basemap.geojson) from Natural Earth GeoJSON (public domain):
//
//   php -d memory_limit=1G tools/make-basemap.php ne_10m_land.geojson ne_10m_admin_0_boundary_lines_land.geojson \
//       ne_10m_admin_1_states_provinces_lines.geojson public/geo/basemap.geojson
//
// Source: https://github.com/nvkelso/natural-earth-vector (geojson/). Land polygons, land borders and the internal
// boundaries of the countries in COUNTRIES (Spain: autonomous communities and provinces; Portugal: regions and
// districts; only 1:10m has them) are clipped to the box below: Europe, North Africa and part of the Middle East,
// which holds every real sensor and its range circle (Iberian Peninsula, Balearic and Canary Islands, Madeira, the
// Azores) with the countries around them, and coordinates are rounded to 0.001°
// (about 100 m). Run once during development: the application never needs internet access.

declare(strict_types=1);

const BOX = ['west' => -32.0, 'south' => 15.0, 'east' => 45.0, 'north' => 72.0];
const DECIMALS = 3;
const COUNTRIES = ['ESP', 'PRT'];

if ($argc !== 5) {
    fwrite(STDERR, "Usage: php tools/make-basemap.php LAND.geojson BORDERS.geojson PROVINCES.geojson OUT.geojson\n");
    exit(2);
}

/** @return list<array<string, mixed>> */
function features(string $file): array
{
    $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    return $data['features'] ?? [];
}

/**
 * Sutherland–Hodgman: clips a closed ring to the box, one edge at a time.
 *
 * @param list<array{0: float, 1: float}> $ring
 * @return list<array{0: float, 1: float}>
 */
function clipRing(array $ring): array
{
    $edges = [
        [fn (array $p): bool => $p[0] >= BOX['west'], fn (array $a, array $b): array => cross($a, $b, 0, BOX['west'])],
        [fn (array $p): bool => $p[0] <= BOX['east'], fn (array $a, array $b): array => cross($a, $b, 0, BOX['east'])],
        [fn (array $p): bool => $p[1] >= BOX['south'], fn (array $a, array $b): array => cross($a, $b, 1, BOX['south'])],
        [fn (array $p): bool => $p[1] <= BOX['north'], fn (array $a, array $b): array => cross($a, $b, 1, BOX['north'])],
    ];
    $points = $ring;
    if ($points && $points[0] === $points[count($points) - 1]) {
        array_pop($points);
    }
    foreach ($edges as [$inside, $intersect]) {
        $out = [];
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            $current = $points[$i];
            $previous = $points[($i + $n - 1) % $n];
            if ($inside($current)) {
                if (!$inside($previous)) {
                    $out[] = $intersect($previous, $current);
                }
                $out[] = $current;
            } elseif ($inside($previous)) {
                $out[] = $intersect($previous, $current);
            }
        }
        $points = $out;
        if (!$points) {
            return [];
        }
    }
    $points = simplify($points);
    if (count($points) < 3) {
        return [];
    }
    $points[] = $points[0];
    return $points;
}

/** The point where segment a-b crosses the line coordinate[$axis] = $value. */
function cross(array $a, array $b, int $axis, float $value): array
{
    $t = ($value - $a[$axis]) / ($b[$axis] - $a[$axis]);
    $p = [$a[0] + $t * ($b[0] - $a[0]), $a[1] + $t * ($b[1] - $a[1])];
    $p[$axis] = $value;
    return $p;
}

function inBox(array $p): bool
{
    return $p[0] >= BOX['west'] && $p[0] <= BOX['east'] && $p[1] >= BOX['south'] && $p[1] <= BOX['north'];
}

/**
 * Clips a line to the box: keeps the runs of segments with at least one end inside, cut at the box edge.
 *
 * @return list<list<array{0: float, 1: float}>>
 */
function clipLine(array $line): array
{
    $parts = [];
    $current = [];
    for ($i = 1, $n = count($line); $i < $n; $i++) {
        $a = $line[$i - 1];
        $b = $line[$i];
        $segment = clipSegment($a, $b);
        if (null === $segment) {
            if (count($current) >= 2) {
                $parts[] = $current;
            }
            $current = [];
            continue;
        }
        if (!$current) {
            $current[] = $segment[0];
        }
        $current[] = $segment[1];
        if ($segment[1] !== $b) { // left the box
            $parts[] = $current;
            $current = [];
        }
    }
    if (count($current) >= 2) {
        $parts[] = $current;
    }
    return array_values(array_filter(array_map('simplify', $parts), fn (array $p): bool => count($p) >= 2));
}

/** Liang–Barsky: the part of segment a-b inside the box, or null. */
function clipSegment(array $a, array $b): ?array
{
    [$t0, $t1] = [0.0, 1.0];
    $dx = $b[0] - $a[0];
    $dy = $b[1] - $a[1];
    foreach ([[-$dx, $a[0] - BOX['west']], [$dx, BOX['east'] - $a[0]], [-$dy, $a[1] - BOX['south']], [$dy, BOX['north'] - $a[1]]] as [$p, $q]) {
        if (0.0 == $p) {
            if ($q < 0) {
                return null;
            }
            continue;
        }
        $r = $q / $p;
        if ($p < 0) {
            if ($r > $t1) {
                return null;
            }
            $t0 = max($t0, $r);
        } else {
            if ($r < $t0) {
                return null;
            }
            $t1 = min($t1, $r);
        }
    }
    $start = 0.0 === $t0 ? $a : [$a[0] + $t0 * $dx, $a[1] + $t0 * $dy];
    $end = 1.0 === $t1 ? $b : [$a[0] + $t1 * $dx, $a[1] + $t1 * $dy];
    return [$start, $end];
}

/** Rounds coordinates and drops repeated points. */
function simplify(array $points): array
{
    $out = [];
    foreach ($points as $p) {
        $q = [round($p[0], DECIMALS), round($p[1], DECIMALS)];
        if (!$out || $out[count($out) - 1] !== $q) {
            $out[] = $q;
        }
    }
    return $out;
}

$land = [];
foreach (features($argv[1]) as $feature) {
    $geometry = $feature['geometry'];
    $polygons = 'Polygon' === $geometry['type'] ? [$geometry['coordinates']] : $geometry['coordinates'];
    foreach ($polygons as $polygon) {
        $rings = [];
        foreach ($polygon as $index => $ring) {
            $clipped = clipRing($ring);
            if ($clipped) {
                $rings[] = $clipped;
            } elseif (0 === $index) {
                break; // outer ring outside the box: skip the polygon
            }
        }
        if ($rings) {
            $land[] = $rings;
        }
    }
}

/** @return list<list<array{0: float, 1: float}>> the line features, clipped to the box */
function lines(array $features): array
{
    $out = [];
    foreach ($features as $feature) {
        $geometry = $feature['geometry'];
        $lines = 'LineString' === $geometry['type'] ? [$geometry['coordinates']] : $geometry['coordinates'];
        foreach ($lines as $line) {
            foreach (clipLine($line) as $part) {
                $out[] = $part;
            }
        }
    }
    return $out;
}

$borders = lines(features($argv[2]));

// Internal boundaries: "Admin-1 region boundary" separates regions (Spain's autonomous communities), "Admin-1
// boundary" separates provinces (districts in Portugal) inside one. A line with no name on either side is no boundary
// between two of them: lines across the sea (Valencia to the Balearic Islands, Tenerife to Gran Canaria) and stubs
// on the coast.
$internal = array_filter(features($argv[3]), fn (array $f): bool => in_array($f['properties']['ADM0_A3'], COUNTRIES, true)
    && ('' !== (string) $f['properties']['NAME_L'] || '' !== (string) $f['properties']['NAME_R']));
$regions = lines(array_filter($internal, fn (array $f): bool => 'Admin-1 region boundary' === $f['properties']['FEATURECLA']));
$provinces = lines(array_filter($internal, fn (array $f): bool => 'Admin-1 boundary' === $f['properties']['FEATURECLA']));

$multiLine = fn (string $kind, array $lines): array => ['type' => 'Feature', 'properties' => ['kind' => $kind],
    'geometry' => ['type' => 'MultiLineString', 'coordinates' => $lines]];
// The box goes in the file: map.js draws the coast from the land's outline, without the stretches cut by the box.
$out = ['type' => 'FeatureCollection', 'bbox' => [BOX['west'], BOX['south'], BOX['east'], BOX['north']], 'features' => [
    ['type' => 'Feature', 'properties' => ['kind' => 'land'], 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => $land]],
    $multiLine('province', $provinces),
    $multiLine('region', $regions),
    $multiLine('border', $borders),
]];
file_put_contents($argv[4], json_encode($out, JSON_THROW_ON_ERROR) . "\n");
printf("%d land polygons, %d border lines, %d region lines, %d province lines, %d bytes\n", count($land),
    count($borders), count($regions), count($provinces), filesize($argv[4]));
