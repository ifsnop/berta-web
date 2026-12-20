// A Leaflet map on the offline base map (geo/basemap.geojson): land, provinces, regions, borders and the coast. There
// are no map tiles, so the application needs no internet access. Used by the sensor map and the KMZ preview map.

const STYLES = {
  land: { stroke: false, fillColor: '#efe9dc', fillOpacity: 1 }, // no outline: it would show the clip box (see coast())
  province: { color: '#c8bda7', weight: 0.7, fill: false },
  region: { color: '#b5a88f', weight: 0.9, fill: false }, // autonomous communities
  border: { color: '#9b8f7a', weight: 1, dashArray: '3 3', fill: false },
  coast: { color: '#4f7896', weight: 1.2, fill: false },
};

let basemap = null; // one download for both maps

/** @return {L.Map} */
export function baseMap(id) {
  const map = L.map(id, { preferCanvas: true, zoomSnap: 0.5, attributionControl: true });
  map.attributionControl.setPrefix(false);
  map.attributionControl.addAttribution('Natural Earth');
  map.setView([40, -4], 5);
  // The base map has a pane of its own, under the sensors and the coverages (overlayPane, 400). Not bringToBack():
  // it sends each layer to the back in turn, which leaves the land on top of the provinces and borders.
  const pane = map.createPane('basemap');
  pane.style.zIndex = 250;
  pane.style.pointerEvents = 'none';
  // A map in a hidden tab has no size: lay it out again when it shows (or its container changes size).
  new ResizeObserver(() => map.invalidateSize()).observe(document.getElementById(id));
  basemap = basemap || fetch('geo/basemap.geojson').then((r) => r.json()).then((geo) => {
    geo.features.push(coast(geo));
    return geo;
  });
  basemap
    .then((geo) => {
      // Drawn in the file's order: land, provinces, regions, borders, coast.
      L.geoJSON(geo, { pane: 'basemap', interactive: false, style: (f) => STYLES[f.properties.kind] ?? STYLES.border })
        .addTo(map);
    })
    .catch(() => { /* the map still works without the outline */ });
  return map;
}

/** The coast: the land's outline without the stretches along the box the base map is cut to, which are not coast. */
function coast(geo) {
  const [west, south, east, north] = geo.bbox ?? []; // none in a copy the browser kept from an earlier version
  const cut = (a, b) => (a[0] === b[0] && (a[0] === west || a[0] === east)) || (a[1] === b[1] && (a[1] === south || a[1] === north));
  const lines = [];
  const land = geo.features.find((f) => f.properties.kind === 'land');
  for (const ring of land.geometry.coordinates.flat()) {
    let line = [ring[0]];
    for (let i = 1; i < ring.length; i++) {
      if (cut(ring[i - 1], ring[i])) {
        lines.push(line);
        line = [];
      }
      line.push(ring[i]);
    }
    lines.push(line);
  }
  return { type: 'Feature', properties: { kind: 'coast' },
    geometry: { type: 'MultiLineString', coordinates: lines.filter((line) => line.length > 1) } };
}

/** Fits the map to some bounds now, or when it first gets a size if it is in a hidden tab. */
export function fitWhenVisible(map, bounds) {
  if (map.getSize().x > 0) {
    map.fitBounds(bounds, { animate: false });
  } else {
    map.once('resize', () => map.fitBounds(bounds, { animate: false }));
  }
}
