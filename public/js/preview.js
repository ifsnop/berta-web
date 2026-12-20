// Preview of a job's KMZ on the sensor map: JSZip opens the KMZ, togeojson turns its KML into GeoJSON with the KML
// styles, and Leaflet draws it over the base map. The KMZ's legend (an image) is shown in a corner of the map.
//
// BERTA writes every placemark with <visibility>0 (Google Earth opens them unticked), so visibility says nothing
// here. A multi-radar KMZ holds the same coverage several times, broken down in folders; its result is the folder
// "multiradar-union" (one placemark per number of radars). That folder is drawn if there is one; otherwise (a
// single-radar KMZ) everything is.

const RESULT_FOLDER = 'multiradar-union';

import { kml } from '../vendor/togeojson-7.1.4/togeojson.es.js';

let jszip = null;

/** JSZip is a classic script: loaded the first time a preview is asked for. */
function loadJsZip() {
  jszip = jszip || new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = 'vendor/jszip-3.10.2/jszip.min.js';
    script.onload = () => resolve(window.JSZip);
    script.onerror = () => {
      jszip = null;
      reject(new Error('No se puede cargar JSZip'));
    };
    document.head.append(script);
  });
  return jszip;
}

export class KmzPreview {
  /**
   * @param {L.Map} map
   * @param {function(boolean): void} onChange called with whether a KMZ is on the map, when one is drawn or taken off
   */
  constructor(map, onChange) {
    this.map = map;
    this.onChange = onChange;
    this.layer = null;
    this.legendUrl = null;
    this.control = L.control({ position: 'bottomleft' });
    this.control.onAdd = () => {
      const box = L.DomUtil.create('div', 'leaflet-bar kmz-preview-box');
      L.DomEvent.disableClickPropagation(box);
      L.DomEvent.disableScrollPropagation(box);
      this.box = box;
      return box;
    };
  }

  /**
   * Draws a KMZ. Placemarks that the KMZ hides (the single-radar folder inside a multi-radar KMZ) are not drawn.
   *
   * @param {string} url where to fetch the KMZ
   * @param {string} title shown in the map's corner
   */
  async show(url, title) {
    const JSZip = await loadJsZip();
    const response = await fetch(url);
    if (!response.ok) {
      throw new Error(`No se puede descargar el KMZ (error ${response.status})`);
    }
    const zip = await JSZip.loadAsync(await response.arrayBuffer());
    const kmlFile = Object.values(zip.files).find((f) => !f.dir && f.name.toLowerCase().endsWith('.kml'));
    if (!kmlFile) {
      throw new Error('El KMZ no contiene ningún KML');
    }
    const doc = new DOMParser().parseFromString(await kmlFile.async('string'), 'application/xml');
    if (doc.getElementsByTagName('parsererror').length) {
      throw new Error('El KML del KMZ no es XML válido');
    }
    keepResultFolder(doc);
    const geo = kml(doc);
    geo.features = geo.features.filter((f) => f.geometry);
    const legend = Object.values(zip.files).find((f) => !f.dir && /\.(png|jpe?g|gif)$/i.test(f.name));
    const legendBlob = legend ? await legend.async('blob') : null;

    this.clear();
    this.layer = L.geoJSON(geo, {
      style: (f) => ({
        color: f.properties.stroke || '#333',
        opacity: f.properties['stroke-opacity'] ?? 0.8,
        weight: Math.min(f.properties['stroke-width'] ?? 1, 2),
        fillColor: f.properties.fill || '#3388ff',
        fillOpacity: f.properties['fill-opacity'] ?? 0.4,
      }),
      onEachFeature: (f, layer) => {
        if (f.properties.name) {
          layer.bindTooltip(String(f.properties.name), { sticky: true });
        }
      },
    }).addTo(this.map);
    this.map.getContainer().scrollIntoView({ block: 'nearest' });
    const bounds = this.layer.getBounds();
    if (bounds.isValid()) {
      // Leaflet ignores a new view while a zoom animation runs (the user's, or the first fit of the sensors): wait
      // for it to end. _animatingZoom is Leaflet's own flag (1.9).
      const fit = () => this.map.fitBounds(bounds.pad(0.1), { animate: false });
      if (this.map._animatingZoom) {
        this.map.once('zoomend', fit);
      } else {
        fit();
      }
    }

    this.control.addTo(this.map);
    this.onChange(true);
    const head = L.DomUtil.create('div', 'd-flex align-items-center gap-2', this.box);
    L.DomUtil.create('strong', 'small', head).textContent = title;
    const close = L.DomUtil.create('button', 'btn-close btn-sm ms-auto', head);
    close.type = 'button';
    close.title = 'Quitar la vista previa';
    close.setAttribute('aria-label', 'Quitar la vista previa');
    close.addEventListener('click', () => this.clear());
    if (!geo.features.length) {
      L.DomUtil.create('div', 'small text-body-secondary', this.box).textContent = 'Sin cobertura dibujable.';
    }
    if (legendBlob) {
      this.legendUrl = URL.createObjectURL(legendBlob);
      const img = L.DomUtil.create('img', 'd-block mt-1', this.box);
      img.src = this.legendUrl;
      img.alt = 'Leyenda';
    }
  }

  /** Takes the KMZ off the map. The job's file is not touched. */
  clear() {
    if (this.layer) {
      this.layer.remove();
      this.layer = null;
    }
    this.control.remove();
    if (this.legendUrl) {
      URL.revokeObjectURL(this.legendUrl);
      this.legendUrl = null;
    }
    this.onChange(false);
  }
}

/** Removes every top-level folder but the multi-radar result, when the KML has one (styles stay: they are not in folders). */
function keepResultFolder(doc) {
  const documentNode = doc.getElementsByTagName('Document')[0];
  if (!documentNode) {
    return;
  }
  const folders = [...documentNode.children].filter((n) => n.localName === 'Folder');
  const name = (folder) => [...folder.children].find((n) => n.localName === 'name')?.textContent.trim();
  if (folders.some((f) => name(f) === RESULT_FOLDER)) {
    folders.filter((f) => name(f) !== RESULT_FOLDER).forEach((f) => f.remove());
  }
}
