// Sensor table (Tabulator) and map (Leaflet). The table's selection is the single source of truth: the map shows
// it and changes it through the table, and the "Sensores elegidos" panel (selections.js) through setSelected() and
// deselect(). In a project (not SASSC) the range is edited in the table (double click: a single click selects the
// row), the project's own sensors can be renamed or deleted, and a v2 screening dropped on the sensor card (or
// chosen with "Subir screening") is added to the project and ticked.
//
// The table and the map are two tabs of the sensor card ("Lista" and "Mapa"), under the same filters: kind (primary,
// secondary, Mode S), usage (civil, military, other), name ("adsb", "psr": each button goes from off to "only those
// whose name contains it" to "hide those whose name contains it", and back; off by default), ticked (one button:
// all, only the ticked ones, only the unticked ones; not kept, since the ticks themselves are not) and the search
// text. They never apply to a selected sensor: it stays visible whatever they say, and hides when deselected.
//
// Each sensor may be calculated with one of its coverage filters, chosen in the "Filtro" column (filters.js manages
// them in a project). A sensor and its filter are one choice: a ticked sensor whose filter is gone is unticked.
// The map draws the sectors of the filter of each ticked sensor, over its range circle.

import { api, notify, formatNumber } from './api.js';
import { dialog, NAME_PATTERN, NAME_HELP } from './dialog.js';
import { baseMap, fitWhenVisible } from './map.js';
import { manageFilters, filterLabel, sectorText } from './filters.js';

const NM = 1852; // metres
const PENINSULA = [[35.9, -9.6], [43.9, 3.4]]; // what the map shows at first: south-west and north-east corners
const FILTER_KEY = 'berta-web.sensor-filters';
const TAB_KEY = 'berta-web.sensor-tab';

export class SensorPicker {
  /**
   * @param {function(string[], Object<string, string>): void} onChange called with the selected sensor names and the
   *     filter chosen for those that have one
   */
  constructor(onChange) {
    this.onChange = onChange;
    this.project = 'SASSC';
    this.readonly = true;
    this.sensors = new Map();
    this.filterOf = new Map(); // sensor → the filter chosen for it (file name)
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
    file.multiple = true;
    document.getElementById('sensor-upload').addEventListener('click', () => file.click());
    file.addEventListener('change', () => {
      if (file.files.length) {
        this.#uploadAll([...file.files]).finally(() => { file.value = ''; });
      }
    });
    this.#setUpDrop();
    this.#dropHint();
    // A table built or changed while its tab is hidden draws no rows: draw it again when the tab shows.
    for (const id of ['tab-sensores', 'sensor-tab-list']) {
      document.getElementById(id).addEventListener('shown.bs.tab', () => this.table.redraw(true));
    }
    this.#setUpTabs();
  }

  /** The tabs "Lista" and "Mapa": the last one used is opened again after a reload. */
  #setUpTabs() {
    for (const button of document.querySelectorAll('#sensor-tabs [data-bs-toggle="tab"]')) {
      button.addEventListener('shown.bs.tab', () => localStorage.setItem(TAB_KEY, button.id));
      if (button.id === localStorage.getItem(TAB_KEY)) {
        this.ready.then(() => bootstrap.Tab.getOrCreateInstance(button).show());
      }
    }
  }

  /** Ticks exactly these sensors (those of this project with a screening), each with its filter or none. */
  setSelected(names, filters = {}) {
    const wanted = new Set(names.filter((n) => this.tickable().has(n)));
    for (const name of wanted) {
      this.#setFilter(name, filters[name] && this.usableFilters(name).has(filters[name]) ? filters[name] : null);
    }
    const current = new Set(this.selected());
    this.table.deselectRow([...current].filter((n) => !wanted.has(n)));
    this.table.selectRow([...wanted].filter((n) => !current.has(n)));
    this.#refresh(); // a filter may have changed without a change of ticks
  }

  /** The filters chosen for the ticked sensors that have one. @return {Object<string, string>} */
  filters() {
    return Object.fromEntries(this.selected().filter((n) => this.filterOf.has(n)).map((n) => [n, this.filterOf.get(n)]));
  }

  /** @return {Set<string>} the filters of a sensor of this project that can be used (BERTA finds no error in them) */
  usableFilters(name) {
    return new Set((this.sensors.get(name)?.filters || []).filter((f) => !f.error).map((f) => f.name));
  }

  #setFilter(name, filter) {
    if ((this.filterOf.get(name) || null) === filter) {
      return;
    }
    if (filter) {
      this.filterOf.set(name, filter);
    } else {
      this.filterOf.delete(name);
    }
    this.table.getRow(name)?.reformat();
  }

  /**
   * A filter chosen in the table. It does not tick the sensor: a cell of the table never changes the selection (as
   * with the range). It is used when the sensor is ticked.
   */
  #chooseFilter(name, filter) {
    this.#setFilter(name, filter || null);
    this.#refresh();
  }

  #filterCell(s) {
    const box = document.createElement('div');
    box.className = 'd-flex gap-1 align-items-center';
    if (s.filters.length) {
      const select = document.createElement('select');
      select.className = 'form-select form-select-sm';
      select.setAttribute('aria-label', `Filtro de ${s.name}`);
      select.append(new Option('Sin filtro', ''));
      for (const f of s.filters) {
        const option = new Option(f.error ? `${filterLabel(s.name, f.name)} (con errores)` : filterLabel(s.name, f.name), f.name);
        option.disabled = Boolean(f.error);
        option.title = f.error ? `No se puede usar: ${f.error}` : f.name;
        select.append(option);
      }
      select.value = this.filterOf.get(s.name) || '';
      select.disabled = !s.screening_ok;
      for (const type of ['click', 'dblclick']) {
        select.addEventListener(type, (e) => e.stopPropagation()); // not a row selection
      }
      select.addEventListener('change', () => this.#chooseFilter(s.name, select.value));
      box.append(select);
    }
    if (!this.readonly && s.screening_ok) {
      const edit = document.createElement('button');
      edit.type = 'button';
      edit.className = 'btn btn-sm btn-outline-secondary filter-manage';
      edit.textContent = s.filters.length ? '✎' : '+';
      edit.title = s.filters.length ? 'Añadir, cambiar o borrar filtros' : 'Añadir un filtro';
      edit.setAttribute('aria-label', `Filtros de ${s.name}`);
      edit.addEventListener('click', (e) => {
        e.stopPropagation();
        manageFilters({ project: this.project, sensor: s, onChanged: (list) => this.#reload(list) });
      });
      box.append(edit);
    }
    return box;
  }

  deselect(name) {
    this.table.deselectRow(name);
  }

  /** @return {Set<string>} the sensors of this project that can be ticked (they have a screening) */
  tickable() {
    return new Set([...this.sensors.values()].filter((s) => s.screening_ok).map((s) => s.name));
  }

  /**
   * The project's sensors after a change made here (a filter, a range, a rename, a deletion, an upload): as when the
   * project is read again, so the selection in use is compared with what the project has now.
   */
  async #reload(sensors) {
    this.onReload?.before();
    await this.load(sensors);
    this.onReload?.after();
  }

  /** Shows a project's sensors (from api/sensors.php). The selection keeps the names that still exist. */
  async load(sensors, project = this.project, readonly = this.readonly) {
    await this.ready;
    this.project = project;
    if (readonly !== this.readonly) {
      this.readonly = readonly;
      this.table.getColumn('actions')[readonly ? 'hide' : 'show']();
      document.getElementById('sensor-upload').classList.toggle('d-none', readonly);
      this.table.redraw(true); // fitColumns does not lay the columns out again by itself
      this.#dropHint();
    }
    const previous = new Set(this.selected());
    this.sensors = new Map(sensors.map((s) => [s.name, s]));
    // A sensor and its filter are one choice: a ticked sensor whose filter is gone (or now has errors) is unticked.
    const lost = [];
    for (const [name, filter] of this.filterOf) {
      if (!this.usableFilters(name).has(filter)) {
        this.filterOf.delete(name);
        if (previous.delete(name)) {
          lost.push(`${name} (${filter})`);
        }
      }
    }
    if (lost.length) {
      notify(`Desmarcados porque su filtro ya no existe o tiene errores: ${lost.join(', ')}.`, 'warning');
    }
    await this.table.replaceData(sensors);
    this.table.selectRow(sensors.filter((s) => previous.has(s.name) && s.screening_ok).map((s) => s.name));
    this.#drawMarkers();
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
          { title: 'Filtro', field: 'filters', minWidth: 130, headerSort: false, cssClass: 'filter-cell',
            headerTooltip: 'Filtro de cobertura para el cálculo: quita sectores de la cobertura del sensor. Uno por sensor.',
            formatter: (cell) => this.#filterCell(cell.getRow().getData()) },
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
    this.map = baseMap('map');
    // The Iberian Peninsula, not every sensor: the islands would make it too small. After that the view is the
    // user's, also when the project changes.
    fitWhenVisible(this.map, PENINSULA);
    this.ranges = L.layerGroup().addTo(this.map);
    this.sectors = L.layerGroup().addTo(this.map); // the chosen filters of the ticked sensors
    this.markerLayer = L.layerGroup().addTo(this.map);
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
      await this.#reload(list);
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
        await this.#reload(list);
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
        await this.#reload(await api.deleteSensor(this.project, s.name));
      } catch (e) {
        notify(e.message);
      }
    }
  }

  /** Screenings dropped on the sensor card: only in a project, where they become sensors of it. */
  #setUpDrop() {
    const card = document.getElementById('sensors-card');
    const hasFiles = (e) => [...(e.dataTransfer?.types || [])].includes('Files');
    let depth = 0; // dragenter and dragleave also fire for every child element
    card.addEventListener('dragenter', (e) => {
      if (hasFiles(e)) {
        depth++;
        card.classList.add('drop-active');
      }
    });
    card.addEventListener('dragleave', (e) => {
      if (hasFiles(e) && --depth <= 0) {
        depth = 0;
        card.classList.remove('drop-active');
      }
    });
    card.addEventListener('dragover', (e) => {
      if (hasFiles(e)) {
        e.preventDefault();
        e.dataTransfer.dropEffect = this.readonly ? 'none' : 'copy';
      }
    });
    card.addEventListener('drop', (e) => {
      if (!hasFiles(e)) {
        return;
      }
      e.preventDefault();
      depth = 0;
      card.classList.remove('drop-active');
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
      : 'Arrastra aquí el screening (versión 2) de un radar nuevo para añadirlo al proyecto.';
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
        await this.#reload(answer.sensors);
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
      const filter = this.filterOf.get(s.name);
      label.append(box2, `${s.name} (${formatNumber(s.range_nm)} NM)${filter ? `, filtro ${filterLabel(s.name, filter)}` : ''}`
        + `${s.screening_ok ? '' : ' — sin screening'}`);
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
    // part of the name → 'only' or 'hide'; absent: not filtered. Saved before 'hide' existed as a list of 'only' parts.
    this.nameParts = new Map(Array.isArray(saved.names) ? saved.names.map((n) => [n, 'only'])
      : Object.entries(saved.names || {}).filter(([, mode]) => NAME_MODES.includes(mode)));
    const save = () => localStorage.setItem(FILTER_KEY, JSON.stringify({ kinds: [...this.kinds], usages: [...this.usages],
      names: Object.fromEntries(this.nameParts) }));
    for (const box of document.querySelectorAll('#sensor-filters input[type="checkbox"]')) {
      const { kind, usage } = box.dataset;
      const [set, value] = kind ? [this.kinds, kind] : [this.usages, usage];
      box.checked = set.has(value);
      box.addEventListener('change', () => {
        box.checked ? set.add(value) : set.delete(value);
        save();
        this.#applyFilters();
      });
    }
    this.tickedMode = null; // null: all; 'ticked': only the ticked sensors; 'unticked': only the others
    const ticked = document.getElementById('ticked-filter');
    showTickedMode(ticked, null);
    ticked.addEventListener('click', () => {
      this.tickedMode = { null: 'ticked', ticked: 'unticked', unticked: null }[this.tickedMode];
      showTickedMode(ticked, this.tickedMode);
      this.#applyFilters();
    });
    for (const button of document.querySelectorAll('#sensor-filters .name-filter')) {
      const part = button.dataset.name;
      showNameMode(button, this.nameParts.get(part));
      button.addEventListener('click', () => {
        const next = { undefined: 'only', only: 'hide', hide: undefined }[this.nameParts.get(part)];
        next ? this.nameParts.set(part, next) : this.nameParts.delete(part);
        showNameMode(button, next);
        save();
        this.#applyFilters();
      });
    }
  }

  /** Whether a sensor passes every filter (a selected one is shown anyway). */
  #passes(s) {
    const name = s.name.toLowerCase();
    return this.kinds.has(s.kind) && this.usages.has(s.usage_group)
      && this.#passesName(name)
      && (!this.text || name.includes(this.text) || String(s.type).toLowerCase().includes(this.text));
  }

  /** Of the "only" parts, the name contains one (if there are any); of the "hide" parts, none. */
  #passesName(name) {
    const only = [...this.nameParts].filter(([, mode]) => mode === 'only');
    return (!only.length || only.some(([part]) => name.includes(part)))
      && ![...this.nameParts].some(([part, mode]) => mode === 'hide' && name.includes(part));
  }

  /**
   * A ticked sensor is shown whatever the other filters say, unless only the unticked ones are asked for; with only
   * the ticked ones, nothing else is.
   */
  #shown(s) {
    const ticked = this.selectedNames.has(s.name);
    if (this.tickedMode === 'ticked') {
      return ticked;
    }
    if (this.tickedMode === 'unticked') {
      return !ticked && this.#passes(s);
    }
    return ticked || this.#passes(s);
  }

  #filter(text) {
    this.text = text.trim().toLowerCase();
    this.#applyFilters();
  }

  /** Every filter applies to both the table and the map. */
  #applyFilters() {
    if (!this.table) {
      return;
    }
    this.table.setFilter((s) => this.#shown(s));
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
      // Through the group, not marker.remove(): that leaves it in the group, which would never show it again.
      if (on) {
        this.markerLayer.addLayer(marker);
      } else {
        this.markerLayer.removeLayer(marker);
      }
    }
  }

  #refresh() {
    const selected = new Set(this.selected());
    // A sensor deselected while the filters exclude it hides now.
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
    this.#drawSectors(selected);
    this.onChange([...selected].sort(), this.filters());
  }

  /**
   * The sectors a ticked sensor's filter removes, as grey hatched shapes: from rho_ini to rho_fin (drawn as distance
   * on the ground, though BERTA measures it slant: the shape is a guide, a little short of the real one up high) and
   * from theta_ini clockwise to theta_fin. The flight levels are in the tooltip.
   */
  #drawSectors(selected) {
    this.sectors.clearLayers();
    for (const name of selected) {
      const s = this.sensors.get(name);
      const filter = s && s.filters.find((f) => f.name === this.filterOf.get(name));
      for (const sector of filter?.sectors || []) {
        const shape = sectorShape(s.lat, s.lon, sector);
        if (shape) {
          L.polygon(shape, { color: '#343a40', weight: 1, dashArray: '4 3', fillColor: '#495057', fillOpacity: 0.3 })
            .bindTooltip(`${name}, filtro ${filterLabel(name, filter.name)}: se quita ${sectorText(sector)}`, { sticky: true })
            .addTo(this.sectors);
        }
      }
    }
  }
}

/**
 * The outline of a filter sector around a sensor, as Leaflet polygon rings, or null if it is empty. A full turn with
 * rho_ini > 0 is a ring with a hole.
 */
function sectorShape(lat, lon, { rho_ini_nm: from, rho_fin_nm: to, theta_ini: start, theta_fin: end }) {
  let span = (end - start) % 360;
  if (span <= 0) {
    span += 360; // through the north, or 0 to 360: the whole turn
  }
  if (to <= from) {
    return null;
  }
  const steps = Math.max(2, Math.ceil(span / 2));
  const arc = (nm) => Array.from({ length: steps + 1 }, (_, i) => destination(lat, lon, start + (span * i) / steps, nm * NM));
  if (span >= 360) {
    return from > 0 ? [arc(to), arc(from).reverse()] : [arc(to)];
  }
  return [[...arc(to), ...(from > 0 ? arc(from).reverse() : [[lat, lon]])]];
}

/** The point at a distance (metres) and bearing (degrees from north, clockwise) from another, on a sphere. */
function destination(lat, lon, bearing, metres) {
  const rad = Math.PI / 180;
  const d = metres / 6371008.8;
  const b = bearing * rad;
  const p1 = lat * rad;
  const p2 = Math.asin(Math.sin(p1) * Math.cos(d) + Math.cos(p1) * Math.sin(d) * Math.cos(b));
  const l2 = lon * rad + Math.atan2(Math.sin(b) * Math.sin(d) * Math.cos(p1), Math.cos(d) - Math.sin(p1) * Math.sin(p2));
  return [p2 / rad, l2 / rad];
}

const NAME_MODES = ['only', 'hide'];

/** The ticked filter's button as its state: "Todos" (outline), "Solo marcados", "Sin marcar" (filled). */
function showTickedMode(button, mode) {
  button.textContent = { ticked: 'Solo marcados', unticked: 'Sin marcar' }[mode] || 'Todos';
  button.className = `btn btn-sm ${mode ? 'btn-secondary' : 'btn-outline-secondary'}`;
  button.setAttribute('aria-pressed', String(Boolean(mode)));
  button.title = {
    ticked: 'Solo los sensores marcados. Pulsa para ver solo los que no lo están.',
    unticked: 'Solo los sensores sin marcar (con los demás filtros). Pulsa para verlos todos.',
  }[mode] || 'Todos los sensores que cumplen los filtros, y los marcados. Pulsa para ver solo los marcados.';
}

/** A name button as its state: off (outline), only (filled), hide ("Sin …", red). */
function showNameMode(button, mode) {
  const label = button.dataset.name.toUpperCase();
  button.textContent = mode === 'hide' ? `Sin ${label}` : label;
  button.className = `btn name-filter ${{ only: 'btn-secondary', hide: 'btn-outline-danger' }[mode] || 'btn-outline-secondary'}`;
  button.setAttribute('aria-pressed', String(Boolean(mode)));
  const what = `los sensores con «${button.dataset.name}» en el nombre`;
  button.title = { only: `Solo ${what}. Pulsa para ocultarlos.`, hide: `Ocultos ${what}. Pulsa para no filtrar.` }[mode]
    || `Sin filtrar. Pulsa para ver solo ${what}.`;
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
