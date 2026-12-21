// Sensor table (Tabulator) and map (Leaflet). The table's selection is the single source of truth: the map shows
// it and changes it through the table, and the "Sensores elegidos" panel (selections.js) through setSelected() and
// deselect(). In a project (not SASSC) the range and the cone are edited in the table (double click: a single click selects
// the row); the ✎ button edits the range, the cone of silence, the type and the usage; the project's own sensors can be
// renamed or deleted; and a v2 screening dropped on the sensor card (or chosen with "Subir screening") is added to
// the project and ticked.
//
// The ticked sensors come first in the table, then the rest, each part by name (or by the column the user sorts by).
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
const AREAS_KEY = 'berta-web.map-areas'; // 'off': the map without range circles and filter sectors

/** What a sensor's type and usage may be changed to: Projects::TYPES and USAGES (lib/Projects.php). */
const TYPES = [
  { value: 'ModeS', label: 'Modo S' },
  { value: 'secondary', label: 'Secundario' },
  { value: 'primary', label: 'Primario' },
  { value: 'primary/ModeS', label: 'Primario y modo S' },
  { value: 'primary/secondary', label: 'Primario y secundario' },
];
const USAGES = [
  { value: 'civil en-route', label: 'Civil, en ruta' },
  { value: 'civil approach', label: 'Civil, aproximación' },
  { value: 'civil', label: 'Civil' },
  { value: 'military', label: 'Militar' },
  { value: 'simulated', label: 'Simulado' },
];

const CONE_HELP = 'El ángulo se mide desde la vertical del radar: 0° es justo encima (no quita nada) y 90°, el horizonte (no deja '
  + 'cobertura). Cuanto mayor es, más ancha es la zona sin cobertura.';
const rangeProblem = (nm) => (nm > 0 && nm <= 500 ? null : 'El alcance debe ser mayor que 0 y como mucho 500 NM.');
const coneProblem = (deg) => (deg >= 0 && deg <= 90 ? null : 'El cono de silencio debe estar entre 0 y 90 grados, medidos desde la vertical.');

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
    this.text = '';
    this.selectedNames = new Set();
    this.ready = this.#createTable();
    this.#createMap();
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
    // The map shows, by its own tab or by coming back to the sensors: frame the ticked sensors.
    for (const id of ['tab-sensores', 'sensor-tab-map']) {
      document.getElementById(id).addEventListener('shown.bs.tab', () => this.fitTicked());
    }
    this.#setUpTabs();
  }

  /**
   * Centres the map on the ticked sensors, as close as their whole range circles allow. Without any (or with none
   * shown) the view stays as it was. Only when the map comes into view, never while the user ticks on it.
   */
  fitTicked() {
    if (!document.getElementById('map').offsetWidth) {
      return; // hidden: it is framed when it shows
    }
    const boxes = [...this.selectedNames].map((n) => this.sensors.get(n)).filter((s) => s && this.#shown(s))
      .map((s) => L.latLng(s.lat, s.lon).toBounds(2 * s.range_nm * NM));
    if (boxes.length) {
      this.map.invalidateSize({ pan: false }); // just shown: its size is still the hidden one's
      this.map.fitBounds(boxes.reduce((all, b) => all.extend(b)), { padding: [20, 20], animate: false });
    }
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
    // Ticked sensors first, whatever the column and the direction (which reverses the sorter's answer); equals by name.
    const tickedFirst = (compare) => (a, b, rowA, rowB, column, dir) => {
      const [x, y] = [rowA.getData().name, rowB.getData().name];
      const sign = dir === 'desc' ? -1 : 1;
      return sign * (this.selectedNames.has(y) - this.selectedNames.has(x)) || compare(a, b) || sign * x.localeCompare(y);
    };
    const byText = tickedFirst((a, b) => String(a ?? '').localeCompare(String(b ?? '')));
    const byNumber = tickedFirst((a, b) => a - b);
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
          { title: 'Nombre', field: 'name', minWidth: 120, widthGrow: 2, sorter: byText },
          { title: 'Tipo', field: 'type', minWidth: 80, sorter: byText,
            tooltip: (e, cell) => `Tipo: ${cell.getValue()}. Uso: ${usageLabel(cell.getRow().getData().usage)}` },
          { title: 'NM', field: 'range_nm', hozAlign: 'right', width: 76, sorter: byNumber,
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
          { title: 'Cono', field: 'cone_deg', hozAlign: 'right', width: 66, headerSort: false,
            headerTooltip: `Cono de silencio. ${CONE_HELP} En un proyecto, doble clic para cambiarlo.`,
            editor: 'number', editorParams: { min: 0, max: 90, step: 1, selectContents: true },
            editable: (cell) => this.#canEditRange(cell.getRow().getData()),
            tooltip: (e, cell) => `Cono de silencio: ${formatNumber(cell.getValue())}° desde la vertical`
              + (this.#canEditRange(cell.getRow().getData()) ? '. Doble clic para cambiarlo' : ''),
            formatter: (cell) => {
              cell.getElement().classList.toggle('cell-editable', this.#canEditRange(cell.getRow().getData()));
              return `${formatNumber(cell.getValue())}°`;
            } },
          { title: 'Scr.', field: 'screening_ok', width: 58, headerSort: false, headerTooltip: 'Versión del screening',
            formatter: (cell) => {
              const s = cell.getRow().getData();
              return s.screening_ok ? `v${Number(s.screening_version)}` : '<span class="badge text-bg-secondary" title="Sin screening: no se puede calcular">no</span>';
            } },
          { title: 'Filtro', field: 'filters', minWidth: 130, headerSort: false, cssClass: 'filter-cell',
            headerTooltip: 'Filtro de cobertura para el cálculo: quita sectores de la cobertura del sensor. Uno por sensor.',
            formatter: (cell) => this.#filterCell(cell.getRow().getData()) },
          { title: 'Origen', field: 'origin', width: 116, sorter: byText, headerTooltip: 'De dónde sale el sensor en este proyecto',
            formatter: (cell) => originBadge(cell.getRow().getData()) },
          { field: 'actions', title: '', width: 104, headerSort: false, cssClass: 'sensor-actions', visible: false,
            formatter: (cell) => this.#actionButtons(cell.getRow().getData()) },
        ],
      });
      // A click on an editable range or cone starts a double click to edit it, not a row selection: stop it before it
      // reaches the table (capture phase on the container).
      document.getElementById('sensor-table').parentElement.addEventListener('click', (e) => {
        if (e.target.closest('.tabulator-cell.cell-editable')) {
          e.stopPropagation();
        }
      }, true);
      this.table.on('tableBuilt', resolve);
      this.table.on('rowSelectionChanged', () => this.#refresh());
      this.table.on('cellEdited', (cell) => this.#cellEdited(cell));
    });
  }

  #createMap() {
    this.map = baseMap('map');
    // The Iberian Peninsula, not every sensor: the islands would make it too small. After that the view is the
    // user's, also when the project changes, until the map shows again with ticked sensors (fitTicked).
    fitWhenVisible(this.map, PENINSULA);
    this.ranges = L.layerGroup().addTo(this.map);
    this.sectors = L.layerGroup().addTo(this.map); // the chosen filters of the ticked sensors
    this.markerLayer = L.layerGroup().addTo(this.map);
    this.#addAreasSwitch();
  }

  /** A check box on the map that hides the range circles and the filter sectors, leaving only the sensors. */
  #addAreasSwitch() {
    const control = L.control({ position: 'topright' });
    control.onAdd = () => {
      const label = document.createElement('label');
      label.className = 'leaflet-bar map-switch';
      const box = document.createElement('input');
      box.type = 'checkbox';
      box.id = 'map-areas';
      box.className = 'form-check-input mt-0';
      box.autocomplete = 'off';
      box.checked = localStorage.getItem(AREAS_KEY) !== 'off';
      const apply = () => {
        for (const layer of [this.ranges, this.sectors]) {
          box.checked ? layer.addTo(this.map) : layer.remove();
        }
        this.#drawTicked(); // drawn again, so the sectors go under the sensors
      };
      box.addEventListener('change', () => {
        localStorage.setItem(AREAS_KEY, box.checked ? 'on' : 'off');
        apply();
      });
      label.append(box, 'Alcances y filtros');
      label.title = 'Muestra u oculta los círculos de alcance y los sectores de los filtros de los sensores marcados';
      L.DomEvent.disableClickPropagation(label);
      apply();
      return label;
    };
    control.addTo(this.map);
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

  /** The range or the cone was edited in the table. */
  async #cellEdited(cell) {
    const s = cell.getRow().getData();
    const field = cell.getField();
    const text = String(cell.getValue() ?? '').trim();
    const value = text === '' ? NaN : Number(text); // an emptied cell is not a cone of 0
    const problem = field === 'cone_deg' ? coneProblem(value) : rangeProblem(value);
    if (problem) {
      notify(problem);
      cell.restoreOldValue();
      return;
    }
    if (value === Number(cell.getOldValue())) {
      return;
    }
    try {
      const list = await api.editSensor(this.project, s.name, { [field]: value });
      await this.#reload(list);
      notify(field === 'cone_deg' ? `Cono de silencio de ${s.name}: ${formatNumber(value)}° desde la vertical`
        : `Alcance de ${s.name}: ${formatNumber(value)} NM`, 'success');
    } catch (e) {
      notify(e.message);
      cell.restoreOldValue();
    }
  }

  #actionButtons(s) {
    if (!this.#canEditRange(s)) {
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
    button('✎', 'Editar alcance, cono, tipo y uso', 'secondary', () => this.#edit(s));
    if (s.origin !== 'sassc') {
      button('Aa', 'Renombrar', 'secondary', () => this.#rename(s));
      const hides = this.#hides(s);
      button(hides ? '↺' : '✕', hides ? 'Volver al de SASSC' : 'Borrar', 'danger', () => this.#remove(s));
    }
    return box;
  }

  /** Edits what the .rdb says of a sensor and the user may change; only what changed is sent. */
  async #edit(s) {
    const withCurrent = (options, value) => (options.some((o) => o.value === value) ? options
      : [{ value: value || '', label: `${value || 'Sin indicar'} (actual)` }, ...options]);
    const derived = s.name !== s.base; // the primary BERTA makes from x.rdb
    const both = derived || this.sensors.get(`${s.base}-psr`)?.base === s.base;
    const number = (text) => (text === '' ? NaN : Number(text));
    const answer = await dialog({
      title: `Editar ${s.name}`,
      message: (s.origin === 'sassc' ? 'Es un sensor de SASSC: al guardar se copia al proyecto con los cambios. SASSC no cambia. ' : '')
        + (both ? `El tipo y el uso son comunes a ${s.base} y ${s.base}-psr; el alcance y el cono son solo de ${s.name}.` : ''),
      fields: [
        { name: 'range_nm', label: 'Alcance (NM)', value: String(s.range_nm), type: 'number', attributes: { min: '0', max: '500', step: 'any' } },
        { name: 'cone_deg', label: 'Cono de silencio (grados)', value: String(s.cone_deg), type: 'number', attributes: { min: '0', max: '90', step: 'any' },
          help: `${CONE_HELP} Solo cuenta si el cálculo resta el cono.` },
        { name: 'type', label: 'Tipo', value: s.type || '', options: withCurrent(TYPES, s.type),
          help: `Con primario aparece también ${s.base}-psr, con su propio alcance y su propio cono; sin él, desaparece.` },
        { name: 'usage', label: 'Uso', value: s.usage || '', options: withCurrent(USAGES, s.usage) },
      ],
      confirm: 'Guardar',
      validate: (v) => rangeProblem(number(v.range_nm)) || coneProblem(number(v.cone_deg)),
    });
    if (!answer) {
      return;
    }
    const changes = {};
    for (const key of ['range_nm', 'cone_deg']) {
      if (number(answer[key]) !== s[key]) {
        changes[key] = number(answer[key]);
      }
    }
    for (const key of ['type', 'usage']) {
      if (answer[key] !== (s[key] || '')) {
        changes[key] = answer[key];
      }
    }
    if (!Object.keys(changes).length) {
      return;
    }
    try {
      await this.#reload(await api.editSensor(this.project, s.name, changes));
      notify(`Sensor ${s.name} modificado.`, 'success');
    } catch (e) {
      notify(e.message);
    }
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

  /** The SASSC sensor that shows again if the .rdb of a project sensor goes, also for a primary that SASSC's lacks. */
  #hides(s) {
    const main = this.sensors.get(s.base);
    return s.hides || (main?.base === s.base ? main.hides : null);
  }

  async #remove(s) {
    const hides = this.#hides(s);
    const files = `${s.base}.rdb, sus filtros${s.origin === 'uploaded' ? ' y su screening' : ''}`;
    const ok = await dialog({
      title: hides ? `Volver al ${hides} de SASSC` : `Borrar ${s.name}`,
      message: hides
        ? `Se borra la copia del proyecto (${files}) y vuelve a usarse el ${hides} de SASSC, sin los cambios hechos aquí.`
        : `Se borra el sensor del proyecto (${files}).`,
      confirm: hides ? 'Volver a SASSC' : 'Borrar',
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
        + `${answer.hides ? `; sustituye al ${answer.hides} de SASSC` : ''}. Revisa su tipo, uso y cono con ✎.`, 'success');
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
        .bindTooltip('')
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
    this.#drawTicked();
    this.#count();
  }

  #count() {
    const shown = this.table.getDataCount('active');
    const total = this.sensors.size;
    document.getElementById('sensor-count').textContent = shown === total
      ? `${formatNumber(total)} sensores` : `${formatNumber(shown)} de ${formatNumber(total)} sensores`;
  }

  /**
   * A position's marker is on the map while any of its sensors is shown, and names only those: a radar and its ADS-B
   * often share the position, and the hidden one must not show in the tooltip or in an open popup.
   */
  #showMarkers() {
    for (const marker of this.markers.values()) {
      const names = marker.sensorNames.filter((n) => this.sensors.has(n) && this.#shown(this.sensors.get(n)));
      if (names.join() !== marker.shownNames?.join()) {
        marker.shownNames = names;
        marker.setTooltipContent(names.join(', '));
        if (names.length && marker.isPopupOpen()) {
          marker.getPopup().update();
        }
      }
      // Through the group, not marker.remove(): that leaves it in the group, which would never show it again.
      if (names.length) {
        this.markerLayer.addLayer(marker);
      } else {
        this.markerLayer.removeLayer(marker);
      }
    }
  }

  #refresh() {
    const selected = new Set(this.selected());
    // A sensor deselected while the filters exclude it hides now, and the ticked ones go first: filtering sorts again.
    const changed = selected.size !== this.selectedNames.size || [...selected].some((n) => !this.selectedNames.has(n));
    this.selectedNames = selected;
    if (changed) {
      this.#applyFilters();
    } else {
      this.#drawTicked();
    }
    this.onChange([...selected].sort(), this.filters());
  }

  /** The ticked sensors that are shown: their markers in red, their ranges and the sectors of their filters. */
  #drawTicked() {
    const selected = this.selectedNames;
    for (const marker of this.markers.values()) {
      const on = marker.shownNames?.some((n) => selected.has(n)); // not for a ticked one that "Sin marcar" hides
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
      if (s && this.#shown(s)) {
        L.circle([s.lat, s.lon], { radius: s.range_nm * NM, color: '#dc3545', weight: 1, fillOpacity: 0.04, interactive: false })
          .addTo(this.ranges);
      }
    }
    this.#drawSectors(selected);
  }

  /**
   * The sectors a ticked sensor's filter removes, as grey hatched shapes: from rho_ini to rho_fin (drawn as distance
   * on the ground, though BERTA measures it slant: the shape is a guide, a little short of the real one up high) and
   * from theta_ini clockwise to theta_fin. The flight levels are in the tooltip. They go under the sensors: the map is
   * one canvas, where the shape on top takes the mouse, and a sensor below could not be ticked or show its name.
   */
  #drawSectors(selected) {
    this.sectors.clearLayers();
    for (const name of selected) {
      const s = this.sensors.get(name);
      const filter = s && this.#shown(s) && s.filters.find((f) => f.name === this.filterOf.get(name));
      for (const sector of filter?.sectors || []) {
        const shape = sectorShape(s.lat, s.lon, sector);
        if (shape) {
          L.polygon(shape, { color: '#343a40', weight: 1, dashArray: '4 3', fillColor: '#495057', fillOpacity: 0.3 })
            .bindTooltip(`${name}, filtro ${filterLabel(name, filter.name)}: se quita ${sectorText(sector)}`, { sticky: true })
            .addTo(this.sectors)
            .bringToBack();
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
  button.className = `btn btn-sm btn-outline-secondary${mode ? ' active' : ''}`;
  button.setAttribute('aria-pressed', String(Boolean(mode)));
  button.title = {
    ticked: 'Solo los sensores marcados. Pulsa para ver solo los que no lo están.',
    unticked: 'Solo los sensores sin marcar (con los demás filtros). Pulsa para verlos todos.',
  }[mode] || 'Todos los sensores que cumplen los filtros, y los marcados. Pulsa para ver solo los marcados.';
}

/** A name button as its state: off (outline), only (filled), hide ("Sin …", filled in red). */
function showNameMode(button, mode) {
  const label = button.dataset.name.toUpperCase();
  button.textContent = mode === 'hide' ? `Sin ${label}` : label;
  button.className = `btn btn-outline-secondary name-filter${{ only: ' active', hide: ' active filter-hide' }[mode] || ''}`;
  button.setAttribute('aria-pressed', String(Boolean(mode)));
  const what = `los sensores con «${button.dataset.name}» en el nombre`;
  button.title = { only: `Solo ${what}. Pulsa para ocultarlos.`, hide: `Ocultos ${what}. Pulsa para no filtrar.` }[mode]
    || `Sin filtrar. Pulsa para ver solo ${what}.`;
}

function usageLabel(usage) {
  return USAGES.find((u) => u.value === usage)?.label || usage || 'sin indicar';
}

function originBadge(s) {
  if (s.origin === 'sassc-modified') {
    return '<span class="badge text-bg-warning" title="Copia de SASSC con cambios de este proyecto">modificado</span>';
  }
  if (s.origin === 'uploaded') {
    return `<span class="badge text-bg-info" title="${s.hides ? 'Screening subido; sustituye al de SASSC' : 'Screening subido'}">subido</span>`;
  }
  return '<span class="badge text-bg-light border">SASSC</span>';
}
