// Two sensor lists (Tabulator) and a map (Leaflet). "Seleccionados" holds the sensors chosen for the calculation and
// "Disponibles" the rest; a click on a row (or its + / ✕ button) moves it to the other list, and the map's popups
// do the same. The set of selected names is the single source of truth. In a project (not SASSC) the range is
// edited in either list (double click: a single click on it does not move the row), the project's own sensors can
// be renamed or deleted, and a v2 screening dropped on the lists (or chosen with "Subir screening") is added to the
// project and selected.
//
// Filters by kind (primary, secondary, Mode S) and usage (civil, military, other) apply to the available list and the
// map, never to a selected sensor: it stays on the map when its kind or usage is turned off, and hides when deselected.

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
    this.selectedNames = new Set();
    this.ready = Promise.all([this.#createTable(), this.#createSelectedTable()]);
    this.#createMap();
    this.text = '';
    this.#setUpFilters();
    document.getElementById('sensor-filter').addEventListener('input', (e) => this.#filter(e.target.value));
    document.getElementById('sensor-clear').addEventListener('click', () => this.#setSelection([]));
    document.getElementById('sensor-add-shown').addEventListener('click',
      () => this.#select(this.table.getData('active').map((s) => s.name)));
    // A click on an editable range starts a double click to edit it, not a move to the other list: stop it before
    // it reaches the tables (capture phase on their container).
    document.getElementById('sensor-lists').addEventListener('click', (e) => {
      if (e.target.closest('.tabulator-cell.cell-editable')) {
        e.stopPropagation();
      }
    }, true);
    this.uploadMax = Infinity; // set by app.js from api/config.php
    const file = document.getElementById('sensor-upload-file');
    file.multiple = true;
    document.getElementById('sensor-upload').addEventListener('click', () => file.click());
    file.addEventListener('change', () => {
      if (file.files.length) {
        this.#uploadAll([...file.files]).finally(() => { file.value = ''; });
      }
    });
    this.#setUpDrop();
    this.#dropHint();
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
      this.#dropHint();
    }
    this.sensors = new Map(sensors.map((s) => [s.name, s]));
    await this.table.replaceData(sensors);
    this.#drawMarkers(changed || !this.drawn);
    this.drawn = true;
    this.#setSelection(this.selected()); // keeps the names that still exist and can be calculated
  }

  /** The selected sensor names, sorted. */
  selected() {
    return [...this.selectedNames].sort();
  }

  #select(names) {
    this.#setSelection([...this.selectedNames, ...names]);
  }

  #deselect(names) {
    const out = new Set(names);
    this.#setSelection([...this.selectedNames].filter((n) => !out.has(n)));
  }

  /** Replaces the selection; only sensors of this project with a screening can be selected. */
  #setSelection(names) {
    this.selectedNames = new Set(names.filter((n) => this.sensors.get(n)?.screening_ok));
    const selected = this.selected();
    this.selectedTable.replaceData(selected.map((n) => this.sensors.get(n)));
    document.getElementById('selected-count').textContent = formatNumber(selected.length);
    document.getElementById('sensor-clear').disabled = !selected.length;
    this.#applyFilters();
    this.#refresh();
  }

  /** The range column, shared by both lists. */
  #rangeColumn() {
    return {
      title: 'NM', field: 'range_nm', hozAlign: 'right', width: 76,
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
      },
    };
  }

  /** The + / ✕ column: the same as a click on the row, for the keyboard. */
  static #moveColumn(text, label, action) {
    return {
      field: 'move', title: '', width: 44, hozAlign: 'center', headerSort: false, cssClass: 'sensor-move',
      formatter: (cell) => {
        const s = cell.getRow().getData();
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-outline-secondary';
        b.textContent = text;
        b.disabled = !s.screening_ok;
        b.title = s.screening_ok ? label : 'Sin screening: no se puede calcular';
        b.setAttribute('aria-label', `${label}: ${s.name}`);
        b.addEventListener('click', (e) => {
          e.stopPropagation(); // the row click would do it again
          action(s.name);
        });
        return b;
      },
    };
  }

  #createSelectedTable() {
    return new Promise((resolve) => {
      this.selectedTable = new Tabulator('#selected-table', {
        data: [],
        index: 'name',
        layout: 'fitColumns',
        maxHeight: '240px',
        placeholder: 'Ninguno. Haz clic en un sensor disponible o en el mapa para añadirlo.',
        editTriggerEvent: 'dblclick',
        initialSort: [{ column: 'name', dir: 'asc' }],
        columns: [
          SensorPicker.#moveColumn('✕', 'Quitar de los seleccionados', (name) => this.#deselect([name])),
          { title: 'Nombre', field: 'name', minWidth: 120, widthGrow: 2 },
          { title: 'Tipo', field: 'type', minWidth: 80 },
          this.#rangeColumn(),
          { title: 'Origen', field: 'origin', width: 116, formatter: (cell) => originBadge(cell.getRow().getData()) },
        ],
      });
      this.selectedTable.on('tableBuilt', resolve);
      this.selectedTable.on('rowClick', (e, row) => this.#deselect([row.getData().name]));
      this.selectedTable.on('cellEdited', (cell) => this.#rangeEdited(cell));
    });
  }

  #createTable() {
    return new Promise((resolve) => {
      this.table = new Tabulator('#sensor-table', {
        data: [],
        index: 'name',
        layout: 'fitColumns',
        height: '440px',
        placeholder: 'No hay sensores disponibles',
        editTriggerEvent: 'dblclick',
        initialSort: [{ column: 'name', dir: 'asc' }],
        rowFormatter: (row) => {
          if (!row.getData().screening_ok) {
            row.getElement().classList.add('sensor-unavailable');
          }
        },
        columns: [
          SensorPicker.#moveColumn('+', 'Añadir a los seleccionados', (name) => this.#select([name])),
          { title: 'Nombre', field: 'name', minWidth: 120, widthGrow: 2 },
          { title: 'Tipo', field: 'type', minWidth: 80 },
          this.#rangeColumn(),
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
      this.table.on('tableBuilt', resolve);
      this.table.on('rowClick', (e, row) => {
        if (!e.target.closest('.sensor-actions')) {
          this.#select([row.getData().name]);
        }
      });
      this.table.on('cellEdited', (cell) => this.#rangeEdited(cell));
    });
  }

  #createMap() {
    this.map = L.map('map', { preferCanvas: true, zoomSnap: 0.5, attributionControl: true });
    this.map.attributionControl.setPrefix(false);
    this.map.attributionControl.addAttribution('Natural Earth');
    this.map.setView([40, -4], 5);
    // The map is as tall as the lists next to it, which grow with the selection.
    new ResizeObserver(() => this.map.invalidateSize()).observe(document.getElementById('map'));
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
        this.#deselect(moved.filter((n) => this.sensors.get(n)?.origin === 'sassc'));
        this.#select(moved.map((n) => answer.name + n.slice(s.base.length)));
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

  /** Screenings dropped on the lists: only in a project, where they become sensors of it. */
  #setUpDrop() {
    const zone = document.getElementById('sensors-title').closest('section');
    const box = document.getElementById('selected-box');
    const hasFiles = (e) => [...(e.dataTransfer?.types || [])].includes('Files');
    let depth = 0; // dragenter and dragleave also fire for every child element
    zone.addEventListener('dragenter', (e) => {
      if (hasFiles(e)) {
        depth++;
        box.classList.add('drop-active');
      }
    });
    zone.addEventListener('dragleave', (e) => {
      if (hasFiles(e) && --depth <= 0) {
        depth = 0;
        box.classList.remove('drop-active');
      }
    });
    zone.addEventListener('dragover', (e) => {
      if (hasFiles(e)) {
        e.preventDefault();
        e.dataTransfer.dropEffect = this.readonly ? 'none' : 'copy';
      }
    });
    zone.addEventListener('drop', (e) => {
      if (!hasFiles(e)) {
        return;
      }
      e.preventDefault();
      depth = 0;
      box.classList.remove('drop-active');
      if (this.readonly) {
        notify('Los screenings se añaden a un proyecto: crea uno (o elige uno) y arrastra el fichero de nuevo.');
        return;
      }
      this.#uploadAll([...e.dataTransfer.files]);
    });
  }

  #dropHint() {
    document.getElementById('drop-hint').textContent = this.readonly
      ? 'Para calcular con un radar nuevo, crea un proyecto y arrastra aquí su screening (versión 2).'
      : 'Arrastra aquí el screening (versión 2) de un radar nuevo para añadirlo al proyecto y a los seleccionados.';
  }

  /** Uploads screenings one after another (a 409 asks before each replacement). */
  async #uploadAll(files) {
    for (const file of files) {
      await this.#upload(file);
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
        this.#select([answer.name]);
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
      box2.addEventListener('change', () => (box2.checked ? this.#select([s.name]) : this.#deselect([s.name])));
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

  /**
   * The available list shows the sensors that are not selected and pass every filter; the text filter applies to it
   * only, kind and usage to it and the map.
   */
  #applyFilters() {
    if (!this.table) {
      return;
    }
    const needle = this.text;
    this.table.setFilter((s) => !this.selectedNames.has(s.name) && this.#passes(s)
      && (!needle || s.name.toLowerCase().includes(needle) || String(s.type).toLowerCase().includes(needle)));
    this.#showMarkers();
    this.#count();
  }

  #count() {
    const shown = this.table.getDataCount('active');
    const available = this.sensors.size - this.selectedNames.size;
    document.getElementById('sensor-count').textContent = shown === available
      ? `${formatNumber(available)} disponibles` : `${formatNumber(shown)} de ${formatNumber(available)} disponibles`;
    document.getElementById('sensor-add-shown').disabled = !this.table.getData('active').some((s) => s.screening_ok);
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

  /** Marker colours, range circles and the calculation form follow the selection. */
  #refresh() {
    const selected = this.selectedNames;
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
