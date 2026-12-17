// Sensor table (Tabulator) and map (Leaflet). The table's selection is the single source of truth: the map shows
// it and changes it through the table. In a project (not SASSC) the range is edited in the table (double click:
// a single click selects the row) and the project's own sensors can be renamed or deleted.
//
// Filters by kind (primary, secondary, Mode S) and usage (civil, military, other) apply to the table and the map, but
// never to a selected sensor: it stays visible when its kind or usage is turned off, and hides when deselected.

import { api, notify, formatNumber } from './api.js';
import { dialog, NAME_PATTERN, NAME_HELP } from './dialog.js';

const NM = 1852; // metres
const FILTER_KEY = 'berta-web.sensor-filters';

export class SensorPicker {
  /**
   * @param {function(string[]): void} onChange called with the selected sensor names
   */
  constructor(onChange) {
    this.onChange = onChange;
    this.project = 'SASSC';
    this.readonly = true;
    this.sensors = new Map();
    this.markers = new Map(); // position key → circle marker
    this.ready = this.#createTable();
    this.#createMap();
    this.text = '';
    this.selectedNames = new Set();
    this.#setUpFilters();
    document.getElementById('sensor-filter').addEventListener('input', (e) => this.#filter(e.target.value));
    document.getElementById('sensor-clear').addEventListener('click', () => this.table.deselectRow());
    this.uploadMax = Infinity; // set by app.js from api/config.php
    const file = document.getElementById('sensor-upload-file');
    document.getElementById('sensor-upload').addEventListener('click', () => file.click());
    file.addEventListener('change', () => {
      if (file.files.length) {
        this.#upload(file.files[0]).finally(() => { file.value = ''; });
      }
    });
  }

  /** Shows a project's sensors (from api/sensors.php). The selection keeps the names that still exist. */
  async load(sensors, project = this.project, readonly = this.readonly) {
    await this.ready;
    const changed = project !== this.project;
    this.project = project;
    if (readonly !== this.readonly) {
      this.readonly = readonly;
      this.table.getColumn('actions')[readonly ? 'hide' : 'show']();
      document.getElementById('sensor-upload').classList.toggle('d-none', readonly);
      this.table.redraw(true); // fitColumns does not lay the columns out again by itself
    }
    const previous = new Set(this.selected());
    this.sensors = new Map(sensors.map((s) => [s.name, s]));
    await this.table.replaceData(sensors);
    this.table.selectRow(sensors.filter((s) => previous.has(s.name) && s.screening_ok).map((s) => s.name));
    this.#drawMarkers(changed || !this.drawn);
    this.drawn = true;
    this.#refresh();
    this.#applyFilters();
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
        editTriggerEvent: 'dblclick',
        selectableRowsCheck: (row) => row.getData().screening_ok,
        initialSort: [{ column: 'name', dir: 'asc' }],
        rowFormatter: (row) => {
          if (!row.getData().screening_ok) {
            row.getElement().classList.add('sensor-unavailable');
          }
        },
        columns: [
          { formatter: 'rowSelection', titleFormatter: 'rowSelection', hozAlign: 'center', headerSort: false, width: 44,
            titleFormatterParams: { rowRange: 'active' } }, // select all = the rows the filters show, not hidden ones
          { title: 'Nombre', field: 'name', minWidth: 120, widthGrow: 2 },
          { title: 'Tipo', field: 'type', minWidth: 80 },
          { title: 'NM', field: 'range_nm', hozAlign: 'right', width: 76,
            headerTooltip: 'Alcance en millas náuticas. En un proyecto, doble clic para cambiarlo.',
            editor: 'number', editorParams: { min: 1, max: 500, step: 1, selectContents: true },
            editable: (cell) => this.#canEditRange(cell.getRow().getData()),
            tooltip: (e, cell) => this.#rangeTooltip(cell.getRow().getData()),
            formatter: (cell) => {
              const s = cell.getRow().getData();
              if (this.#canEditRange(s)) {
                cell.getElement().classList.add('cell-editable');
              } else {
                cell.getElement().classList.remove('cell-editable');
              }
              const text = formatNumber(cell.getValue());
              return s.original_range_nm !== null && s.original_range_nm !== undefined && s.original_range_nm !== s.range_nm
                ? `<strong>${text}</strong>` : text;
            } },
          { title: 'Cono', field: 'cone_deg', hozAlign: 'right', width: 66, headerSort: false, headerTooltip: 'Cono de silencio (grados)',
            formatter: (cell) => `${formatNumber(cell.getValue())}°` },
          { title: 'Scr.', field: 'screening_ok', width: 58, headerSort: false, headerTooltip: 'Versión del screening',
            formatter: (cell) => {
              const s = cell.getRow().getData();
              return s.screening_ok ? `v${Number(s.screening_version)}` : '<span class="badge text-bg-secondary" title="Sin screening: no se puede calcular">no</span>';
            } },
          { title: 'Origen', field: 'origin', width: 116, headerTooltip: 'De dónde sale el sensor en este proyecto',
            formatter: (cell) => originBadge(cell.getRow().getData()) },
          { field: 'actions', title: '', width: 72, headerSort: false, cssClass: 'sensor-actions', visible: false,
            formatter: (cell) => this.#actionButtons(cell.getRow().getData()) },
        ],
      });
      // A click on an editable range starts a double click to edit it, not a row selection: stop it before it
      // reaches the table (capture phase on the container).
      document.getElementById('sensor-table').parentElement.addEventListener('click', (e) => {
        if (e.target.closest('.tabulator-cell.cell-editable')) {
          e.stopPropagation();
        }
      }, true);
      this.table.on('tableBuilt', resolve);
      this.table.on('rowSelectionChanged', () => this.#refresh());
      this.table.on('cellEdited', (cell) => this.#rangeEdited(cell));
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
        const styles = {
          land: { stroke: false, fillColor: '#efe9dc', fillOpacity: 1 }, // no outline: it would show the clip box
          province: { color: '#c8bda7', weight: 0.7, fill: false },
          region: { color: '#b5a88f', weight: 0.9, fill: false }, // autonomous communities
          border: { color: '#9b8f7a', weight: 1, dashArray: '3 3', fill: false },
        };
        L.geoJSON(geo, {
          interactive: false,
          style: (f) => styles[f.properties.kind] ?? styles.border,
        }).addTo(this.map).bringToBack();
      })
      .catch(() => { /* the map still works without the outline */ });
  }

  #canEditRange(s) {
    return !this.readonly && (s.origin !== 'sassc' || s.screening_ok);
  }

  #rangeTooltip(s) {
    const parts = [];
    if (s.original_range_nm !== null && s.original_range_nm !== undefined) {
      parts.push(`Alcance en SASSC: ${formatNumber(s.original_range_nm)} NM`);
    }
    if (this.#canEditRange(s)) {
      parts.push('Doble clic para cambiarlo');
    } else if (this.readonly) {
      parts.push('Crea un proyecto para cambiar alcances');
    }
    return parts.join('. ');
  }

  async #rangeEdited(cell) {
    const s = cell.getRow().getData();
    const value = Number(cell.getValue());
    if (!(value > 0 && value <= 500)) {
      notify('El alcance debe ser mayor que 0 y como mucho 500 NM.');
      cell.restoreOldValue();
      return;
    }
    if (value === Number(cell.getOldValue())) {
      return;
    }
    try {
      const list = await api.setRange(this.project, s.name, value);
      await this.load(list);
      notify(`Alcance de ${s.name}: ${formatNumber(value)} NM`, 'success');
    } catch (e) {
      notify(e.message);
      cell.restoreOldValue();
    }
  }

  #actionButtons(s) {
    if (this.readonly || s.origin === 'sassc') {
      return '';
    }
    const box = document.createElement('div');
    box.className = 'd-flex gap-1';
    const button = (text, label, kind, action) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = `btn btn-outline-${kind}`;
      b.textContent = text;
      b.title = label;
      b.setAttribute('aria-label', `${label}: ${s.name}`);
      b.addEventListener('click', (e) => {
        e.stopPropagation(); // not a row selection
        action();
      });
      box.append(b);
    };
    button('✎', 'Renombrar', 'secondary', () => this.#rename(s));
    button(s.hides ? '↺' : '✕', s.hides ? 'Volver al de SASSC' : 'Borrar', 'danger', () => this.#remove(s));
    return box;
  }

  async #rename(s) {
    const both = s.name === s.base && this.sensors.has(`${s.base}-psr`) && this.sensors.get(`${s.base}-psr`).base === s.base;
    const answer = await dialog({
      title: `Renombrar ${s.name}`,
      message: (s.base !== s.name || both
        ? `El fichero ${s.base}.rdb define también el primario: se renombran los dos (nombre y nombre-psr). `
        : '')
        + (s.hides ? `Al renombrarlo vuelve a verse el ${s.hides} de SASSC.` : ''),
      fields: [{ name: 'name', label: 'Nuevo nombre', value: s.base, help: NAME_HELP, required: true }],
      confirm: 'Renombrar',
      validate: (v) => (NAME_PATTERN.test(v.name) ? null : `Nombre no válido. ${NAME_HELP}`),
    });
    if (answer && answer.name !== s.base) {
      try {
        // The selection follows the rename: x → new, x-psr → new-psr, for the sensors of that .rdb.
        const moved = this.selected().filter((n) => this.sensors.get(n)?.base === s.base);
        const list = await api.renameSensor(this.project, s.name, answer.name);
        await this.load(list);
        this.table.deselectRow(moved.filter((n) => this.sensors.get(n)?.origin === 'sassc'));
        this.table.selectRow(moved.map((n) => answer.name + n.slice(s.base.length)).filter((n) => this.sensors.has(n)));
      } catch (e) {
        notify(e.message);
      }
    }
  }

  async #remove(s) {
    const ok = await dialog({
      title: s.hides ? `Volver al ${s.name} de SASSC` : `Borrar ${s.name}`,
      message: s.hides
        ? `Se borra la copia del proyecto (${s.base}.rdb y su screening) y vuelve a usarse el ${s.hides} de SASSC con su alcance original.`
        : `Se borra el sensor del proyecto (${s.base}.rdb y su screening).`,
      confirm: s.hides ? 'Volver a SASSC' : 'Borrar',
      danger: true,
    });
    if (ok) {
      try {
        await this.load(await api.deleteSensor(this.project, s.name));
      } catch (e) {
        notify(e.message);
      }
    }
  }

  async #upload(file) {
    if (file.size > this.uploadMax) {
      notify(`${file.name} ocupa ${formatNumber(Math.ceil(file.size / 1048576))} MB; el máximo es ${formatNumber(Math.floor(this.uploadMax / 1048576))} MB.`);
      return;
    }
    const button = document.getElementById('sensor-upload');
    const project = this.project;
    button.disabled = true;
    button.textContent = 'Comprobando…';
    try {
      let answer;
      try {
        answer = await api.uploadScreening(project, file);
      } catch (e) {
        if (e.status !== 409 || !e.data?.name) {
          throw e;
        }
        const replace = await dialog({
          title: `Sustituir ${e.data.name}`,
          message: `El proyecto ya tiene un sensor ${e.data.name}. Si sigues, se sustituye por el de ${file.name}. Los trabajos ya lanzados no cambian.`,
          confirm: 'Sustituir',
          danger: true,
        });
        if (!replace) {
          return;
        }
        answer = await api.uploadScreening(project, file, true);
      }
      if (project === this.project) {
        await this.load(answer.sensors);
        this.table.selectRow(answer.name);
        this.#filter('');
        document.getElementById('sensor-filter').value = answer.name;
        this.#filter(answer.name);
      }
      notify(`Sensor ${answer.name} ${answer.replaced ? 'sustituido en' : 'añadido a'} ${project}`
        + (answer.hides ? `; sustituye al ${answer.hides} de SASSC.` : '.'), 'success');
    } catch (e) {
      notify(e.status === 422 ? `${file.name} no es un screening válido: ${e.message}` : e.message);
    } finally {
      button.disabled = false;
      button.textContent = 'Subir screening';
    }
  }

  #drawMarkers(fit) {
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
    if (fit && all.length) {
      this.map.fitBounds(L.latLngBounds(all.map((s) => [s.lat, s.lon])).pad(0.15), { animate: false });
    }
  }

  #popup(sensors) {
    const box = document.createElement('div');
    const selected = new Set(this.selected());
    for (const s of [...sensors].filter((x) => this.#shown(x)).sort((a, b) => a.name.localeCompare(b.name))) {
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

  #setUpFilters() {
    const saved = (() => {
      try {
        return JSON.parse(localStorage.getItem(FILTER_KEY)) || {};
      } catch (e) {
        return {};
      }
    })();
    this.kinds = new Set(saved.kinds || ['primary', 'secondary', 'modes']);
    this.usages = new Set(saved.usages || ['civil', 'military', 'other']);
    for (const box of document.querySelectorAll('#sensor-filters input[data-kind], #sensor-filters input[data-usage]')) {
      const [set, value] = box.dataset.kind ? [this.kinds, box.dataset.kind] : [this.usages, box.dataset.usage];
      box.checked = set.has(value);
      box.addEventListener('change', () => {
        box.checked ? set.add(value) : set.delete(value);
        localStorage.setItem(FILTER_KEY, JSON.stringify({ kinds: [...this.kinds], usages: [...this.usages] }));
        this.#applyFilters();
      });
    }
  }

  /** Whether a sensor passes the kind and usage filters (a selected one is shown anyway). */
  #passes(s) {
    return this.kinds.has(s.kind) && this.usages.has(s.usage_group);
  }

  #shown(s) {
    return this.selectedNames.has(s.name) || this.#passes(s);
  }

  #filter(text) {
    this.text = text.trim().toLowerCase();
    this.#applyFilters();
  }

  /** The text filter applies to the table only; kind and usage to the table and the map. */
  #applyFilters() {
    if (!this.table) {
      return;
    }
    const needle = this.text;
    this.table.setFilter((s) => this.#shown(s)
      && (!needle || s.name.toLowerCase().includes(needle) || String(s.type).toLowerCase().includes(needle)));
    this.#showMarkers();
    this.#count();
  }

  #count() {
    const shown = this.table.getDataCount('active');
    const total = this.sensors.size;
    document.getElementById('sensor-count').textContent = shown === total
      ? `${formatNumber(total)} sensores` : `${formatNumber(shown)} de ${formatNumber(total)} sensores`;
  }

  /** A position's marker is on the map while any of its sensors is shown. */
  #showMarkers() {
    for (const marker of this.markers.values()) {
      const on = marker.sensorNames.some((n) => this.sensors.has(n) && this.#shown(this.sensors.get(n)));
      if (on && !this.markerLayer.hasLayer(marker)) {
        marker.addTo(this.markerLayer);
      } else if (!on && this.markerLayer.hasLayer(marker)) {
        marker.remove();
      }
    }
  }

  #refresh() {
    const selected = new Set(this.selected());
    // A sensor deselected while its kind or usage is filtered out hides now.
    const changed = selected.size !== this.selectedNames.size || [...selected].some((n) => !this.selectedNames.has(n));
    this.selectedNames = selected;
    if (changed) {
      this.#applyFilters();
    }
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

function originBadge(s) {
  if (s.origin === 'sassc-modified') {
    return '<span class="badge text-bg-warning" title="Copia de SASSC con el alcance cambiado">modificado</span>';
  }
  if (s.origin === 'uploaded') {
    return `<span class="badge text-bg-info" title="${s.hides ? 'Screening subido; sustituye al de SASSC' : 'Screening subido'}">subido</span>`;
  }
  return '<span class="badge text-bg-light border">SASSC</span>';
}
