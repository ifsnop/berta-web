// Sensor table (Tabulator) and map (Leaflet). The table's selection is the single source of truth: the map shows
// it and changes it through the table.

import { formatNumber } from './api.js';

const NM = 1852; // metres

export class SensorPicker {
  /**
   * @param {function(string[]): void} onChange called with the selected sensor names
   */
  constructor(onChange) {
    this.onChange = onChange;
    this.sensors = new Map();
    this.markers = new Map(); // position key → circle marker
    this.ready = this.#createTable();
    this.#createMap();
    document.getElementById('sensor-filter').addEventListener('input', (e) => this.#filter(e.target.value));
    document.getElementById('sensor-clear').addEventListener('click', () => this.table.deselectRow());
  }

  /** Shows a new list of sensors (from api/sensors.php). The selection keeps the names that still exist. */
  async load(sensors) {
    await this.ready;
    const previous = new Set(this.selected());
    this.sensors = new Map(sensors.map((s) => [s.name, s]));
    await this.table.replaceData(sensors);
    this.table.selectRow(sensors.filter((s) => previous.has(s.name) && s.screening_ok).map((s) => s.name));
    this.#drawMarkers();
    this.#refresh();
  }

  selected() {
    return this.table ? this.table.getSelectedData().map((s) => s.name).sort() : [];
  }

  #createTable() {
    return new Promise((resolve) => {
      this.table = new Tabulator('#sensor-table', {
        data: [],
        index: 'name',
        layout: 'fitColumns',
        height: '520px',
        placeholder: 'No hay sensores',
        selectableRows: true,
        selectableRowsCheck: (row) => row.getData().screening_ok,
        initialSort: [{ column: 'name', dir: 'asc' }],
        rowFormatter: (row) => {
          if (!row.getData().screening_ok) {
            row.getElement().classList.add('sensor-unavailable');
          }
        },
        columns: [
          { formatter: 'rowSelection', titleFormatter: 'rowSelection', hozAlign: 'center', headerSort: false, width: 44 },
          { title: 'Nombre', field: 'name', minWidth: 130, widthGrow: 2 },
          { title: 'Tipo', field: 'type', minWidth: 90 },
          { title: 'NM', field: 'range_nm', hozAlign: 'right', width: 84, headerTooltip: 'Alcance en millas náuticas',
            formatter: (cell) => formatNumber(cell.getValue()) },
          { title: 'Cono', field: 'cone_deg', hozAlign: 'right', width: 92, headerTooltip: 'Cono de silencio (grados)',
            formatter: (cell) => `${formatNumber(cell.getValue())}°` },
          { title: 'Scr.', field: 'screening_ok', width: 84, headerTooltip: 'Versión del screening',
            formatter: (cell) => {
              const s = cell.getRow().getData();
              return s.screening_ok ? `v${Number(s.screening_version)}` : '<span class="badge text-bg-secondary" title="Sin screening: no se puede calcular">no</span>';
            } },
        ],
      });
      this.table.on('tableBuilt', resolve);
      this.table.on('rowSelectionChanged', () => this.#refresh());
    });
  }

  #createMap() {
    this.map = L.map('map', { preferCanvas: true, zoomSnap: 0.5, attributionControl: true });
    this.map.attributionControl.setPrefix(false);
    this.map.attributionControl.addAttribution('Natural Earth');
    this.map.setView([40, -4], 5);
    this.ranges = L.layerGroup().addTo(this.map);
    this.markerLayer = L.layerGroup().addTo(this.map);
    fetch('geo/basemap.geojson')
      .then((r) => r.json())
      .then((geo) => {
        L.geoJSON(geo, {
          interactive: false,
          style: (f) => (f.properties.kind === 'land'
            ? { stroke: false, fillColor: '#efe9dc', fillOpacity: 1 } // no outline: it would show the clip box
            : { color: '#9b8f7a', weight: 0.8, dashArray: '3 3', fill: false }),
        }).addTo(this.map).bringToBack();
      })
      .catch(() => { /* the map still works without the outline */ });
  }

  #drawMarkers() {
    this.markerLayer.clearLayers();
    this.markers.clear();
    // Sensors at the same position (x and x-psr, several definitions of one site) share a marker.
    const groups = new Map();
    for (const s of this.sensors.values()) {
      const key = `${s.lat.toFixed(4)},${s.lon.toFixed(4)}`;
      if (!groups.has(key)) {
        groups.set(key, []);
      }
      groups.get(key).push(s);
    }
    for (const [key, sensors] of groups) {
      const marker = L.circleMarker([sensors[0].lat, sensors[0].lon], { radius: 5, weight: 1.5 })
        .bindTooltip(sensors.map((s) => s.name).join(', '))
        .bindPopup(() => this.#popup(sensors), { minWidth: 160 });
      marker.sensorNames = sensors.map((s) => s.name);
      this.markers.set(key, marker);
      marker.addTo(this.markerLayer);
    }
    const all = [...this.sensors.values()];
    if (all.length) {
      this.map.fitBounds(L.latLngBounds(all.map((s) => [s.lat, s.lon])).pad(0.15));
    }
  }

  #popup(sensors) {
    const box = document.createElement('div');
    const selected = new Set(this.selected());
    for (const s of [...sensors].sort((a, b) => a.name.localeCompare(b.name))) {
      const label = document.createElement('label');
      const box2 = document.createElement('input');
      box2.type = 'checkbox';
      box2.className = 'form-check-input me-1';
      box2.checked = selected.has(s.name);
      box2.disabled = !s.screening_ok;
      box2.addEventListener('change', () => (box2.checked ? this.table.selectRow(s.name) : this.table.deselectRow(s.name)));
      label.append(box2, `${s.name} (${formatNumber(s.range_nm)} NM)${s.screening_ok ? '' : ' — sin screening'}`);
      box.append(label);
    }
    return box;
  }

  #filter(text) {
    const needle = text.trim().toLowerCase();
    if (!needle) {
      this.table.clearFilter();
      return;
    }
    this.table.setFilter((s) => s.name.toLowerCase().includes(needle) || String(s.type).toLowerCase().includes(needle));
  }

  #refresh() {
    const selected = new Set(this.selected());
    for (const marker of this.markers.values()) {
      const on = marker.sensorNames.some((n) => selected.has(n));
      marker.setStyle(on
        ? { color: '#b02a37', fillColor: '#dc3545', fillOpacity: 0.9, radius: 6 }
        : { color: '#3d6b99', fillColor: '#6ea8de', fillOpacity: 0.7, radius: 5 });
      if (on) {
        marker.bringToFront();
      }
    }
    this.ranges.clearLayers();
    for (const name of selected) {
      const s = this.sensors.get(name);
      if (s) {
        L.circle([s.lat, s.lon], { radius: s.range_nm * NM, color: '#dc3545', weight: 1, fillOpacity: 0.04, interactive: false })
          .addTo(this.ranges);
      }
    }
    this.onChange([...selected].sort());
  }
}
