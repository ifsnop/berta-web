// A Leaflet map on the offline base map (geo/basemap.geojson): land, provinces, regions and borders. There are no
// map tiles, so the application needs no internet access. Used by the sensor map and the KMZ preview map.

const STYLES = {
  land: { stroke: false, fillColor: '#efe9dc', fillOpacity: 1 }, // no outline: it would show the clip box
  province: { color: '#c8bda7', weight: 0.7, fill: false },
  region: { color: '#b5a88f', weight: 0.9, fill: false }, // autonomous communities
  border: { color: '#9b8f7a', weight: 1, dashArray: '3 3', fill: false },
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
  basemap = basemap || fetch('geo/basemap.geojson').then((r) => r.json());
  basemap
    .then((geo) => {
      // Drawn in the file's order: land, provinces, regions, borders.
      L.geoJSON(geo, { pane: 'basemap', interactive: false, style: (f) => STYLES[f.properties.kind] ?? STYLES.border })
        .addTo(map);
    })
    .catch(() => { /* the map still works without the outline */ });
  return map;
}

/** Fits the map to some bounds now, or when it first gets a size if it is in a hidden tab. */
export function fitWhenVisible(map, bounds) {
  if (map.getSize().x > 0) {
    map.fitBounds(bounds, { animate: false });
  } else {
    map.once('resize', () => map.fitBounds(bounds, { animate: false }));
  }
}
