// "Sensores elegidos" panel and the "Selecciones" tab.
//
// The ticked sensors (the table's selection, sensors.js) are shown as chips, each with an × that unticks it. They
// can be saved as a named selection ("drna centro"), which is global: each project ticks the sensors of it that it
// has. With a selection in use, ticking or unticking makes "cambios sin guardar": "Guardar cambios" writes them and
// "Cancelar" goes back to the last saved state. Sensors of the selection that this project lacks are kept when
// saving: only the ones the project has can change here.
//
// A selection keeps the filter chosen for each sensor (filters: sensor → filter file name): a sensor and its filter
// are one choice. Using it ticks each sensor with its filter; a sensor whose filter this project lacks (or has with
// errors) counts as lacking, and is never calculated with no filter or another one. Changing a ticked sensor's
// filter is an unsaved change, like ticking a sensor.

import { api, notify, formatNumber } from './api.js';
import { dialog } from './dialog.js';
import { filterLabel } from './filters.js';

const ACTIVE_KEY = 'berta-web.selection';

export class Selections {
  /**
   * @param {import('./sensors.js').SensorPicker} picker
   * @param {function(string): void} showTab shows a tab by name ('sensores')
   */
  constructor(picker, showTab) {
    this.picker = picker;
    this.showTab = showTab;
    this.list = []; // the saved selections, by name
    this.active = null; // id of the selection in use
    this.applied = new Set(); // what the selection in use ticks in this project, as last saved
    this.appliedFilters = {}; // and with which filters
    this.ticked = [];
    this.tickedFilters = {};
    this.wasDirty = false;
    const on = (id, action) => document.getElementById(id).addEventListener('click', () => action());
    document.getElementById('selection-select').addEventListener('change', (e) => this.#choose(e.target.value || null));
    on('selection-save', () => this.#save());
    on('selection-cancel', () => this.picker.setSelected([...this.applied], this.appliedFilters));
    on('selection-save-as', () => this.#create());
    on('selection-rename', () => this.current && this.#rename(this.current));
    on('selection-delete', () => this.current && this.#remove(this.current));
    on('selections-new', () => this.#create());
    window.addEventListener('beforeunload', (e) => {
      if (this.dirty) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
  }

  /** The selection in use, or null. */
  get current() {
    return this.list.find((s) => s.id === this.active) || null;
  }

  /** Whether the ticked sensors, or their filters, differ from the selection in use. */
  get dirty() {
    return Boolean(this.current) && (!sameSet(this.ticked, this.applied) || this.#filterChanges().length > 0);
  }

  /** Ticked sensors of the selection in use whose filter is not the saved one. */
  #filterChanges() {
    return this.ticked.filter((n) => this.applied.has(n) && (this.tickedFilters[n] || null) !== (this.appliedFilters[n] || null));
  }

  /** Reads the saved selections again (others may have changed them). */
  async load() {
    try {
      this.list = await api.selections();
    } catch (e) {
      notify(`No se pueden cargar las selecciones: ${e.message}`);
      return;
    }
    if (this.active && !this.current) {
      notify('La selección que estabas usando ya no existe: la ha borrado otra persona.', 'warning');
      this.#setActive(null);
    }
    this.#render();
  }

  /** At start, once the project's sensors are shown: the selection used last time, if it still exists. */
  restore() {
    const id = localStorage.getItem(ACTIVE_KEY);
    if (id && this.list.some((s) => s.id === id)) {
      this.#apply(id);
    }
  }

  /** The ticked sensors or their filters changed: in the table, on the map, by a chip's × or from here. */
  setTicked(names, filters = {}) {
    this.ticked = names;
    this.tickedFilters = filters;
    this.#render();
  }

  /** Called before the project's sensors are read again, and projectLoaded() after. */
  beforeProjectLoad() {
    this.wasDirty = this.dirty;
  }

  /**
   * Another project, or the same one read again. Without unsaved changes the selection in use is applied again
   * (it may have changed); with them the ticks stay as they are, still unsaved.
   */
  projectLoaded() {
    if (!this.current) {
      this.#render();
    } else if (this.wasDirty) {
      this.applied = this.#inProject(this.current);
      this.appliedFilters = this.#filtersOf(this.current, this.applied);
      this.#render();
    } else {
      this.#apply(this.active);
    }
  }

  /** The sensors of a selection that this project can tick: it has them and, if they have a filter, that filter. */
  #inProject(selection) {
    return new Set(selection.sensors.filter((n) => this.#canTick(selection, n)));
  }

  #canTick(selection, name) {
    const filter = selection.filters?.[name];
    return this.picker.tickable().has(name) && (!filter || this.picker.usableFilters(name).has(filter));
  }

  #filtersOf(selection, names) {
    return Object.fromEntries([...names].filter((n) => selection.filters?.[n]).map((n) => [n, selection.filters[n]]));
  }

  #setActive(id) {
    this.active = id;
    if (id) {
      localStorage.setItem(ACTIVE_KEY, id);
    } else {
      localStorage.removeItem(ACTIVE_KEY);
    }
  }

  /** Uses a saved selection: ticks exactly its sensors that this project has. */
  #apply(id) {
    this.#setActive(id);
    this.applied = this.#inProject(this.current);
    this.appliedFilters = this.#filtersOf(this.current, this.applied);
    this.picker.setSelected([...this.applied], this.appliedFilters);
    this.#render();
  }

  /** Asks before losing unsaved changes; true if there are none or the user discards them. */
  async #mayLeave() {
    if (!this.dirty) {
      return true;
    }
    return Boolean(await dialog({
      title: 'Cambios sin guardar',
      message: `La selección «${this.current.name}» tiene cambios sin guardar. Si sigues, se pierden.`,
      confirm: 'Descartar los cambios',
      danger: true,
    }));
  }

  async #choose(id) {
    if (id === this.active) {
      return;
    }
    if (!(await this.#mayLeave())) {
      this.#render(); // the dropdown goes back to the selection in use
      return;
    }
    if (id) {
      this.#apply(id);
    } else {
      this.#setActive(null); // the ticks stay, no longer tied to a selection
      this.#render();
    }
  }

  async #use(selection) {
    await this.#choose(selection.id);
    if (this.active === selection.id) {
      this.showTab('sensores');
    }
  }

  async #save() {
    const selection = this.current;
    if (!selection) {
      return;
    }
    // Not in this project (or without their filter here), and not ticked now: unchanged, with their filters.
    const kept = selection.sensors.filter((n) => !this.#canTick(selection, n) && !this.ticked.includes(n));
    const filters = { ...this.#filtersOf(selection, kept), ...this.tickedFilters };
    try {
      const saved = await api.updateSelection(selection.id, { sensors: [...new Set([...kept, ...this.ticked])].sort(), filters });
      this.#replace(saved);
      this.applied = new Set(this.ticked);
      this.appliedFilters = { ...this.tickedFilters };
      notify(`Selección «${saved.name}» guardada.`, 'success');
    } catch (e) {
      notify(e.message);
      if (e.status === 404) {
        await this.load();
      }
    }
    this.#render();
  }

  /** A new selection with the ticked sensors (from "Guardar como selección…" or "Nueva"). */
  async #create() {
    const sensors = [...this.ticked];
    const filters = { ...this.tickedFilters };
    const answer = await dialog({
      title: 'Nueva selección',
      message: (sensors.length
        ? `Con los ${formatNumber(sensors.length)} sensores marcados ahora: ${sensors.join(', ')}.`
        : 'Sin sensores: márcalos después en la lista y pulsa «Guardar cambios».')
        + (this.dirty ? ` La selección «${this.current.name}» no cambia.` : ''),
      fields: [{ name: 'name', label: 'Nombre', value: '', help: 'Por ejemplo, «drna centro».', required: true }],
      confirm: 'Crear',
      validate: (v) => (v.name.trim() ? null : 'Escribe un nombre.'),
    });
    if (!answer) {
      return;
    }
    try {
      const created = await api.createSelection(answer.name, sensors, filters);
      this.list.push(created);
      this.#sort();
      this.#setActive(created.id);
      this.applied = new Set(sensors);
      this.appliedFilters = filters;
      notify(`Selección «${created.name}» creada.`, 'success');
    } catch (e) {
      notify(e.message);
    }
    this.#render();
  }

  async #rename(selection) {
    const answer = await dialog({
      title: `Renombrar «${selection.name}»`,
      fields: [{ name: 'name', label: 'Nuevo nombre', value: selection.name, required: true }],
      confirm: 'Renombrar',
      validate: (v) => (v.name.trim() ? null : 'Escribe un nombre.'),
    });
    if (!answer || answer.name.trim() === selection.name) {
      return;
    }
    try {
      this.#replace(await api.updateSelection(selection.id, { name: answer.name }));
      this.#sort();
    } catch (e) {
      notify(e.message);
      if (e.status === 404) {
        await this.load();
      }
    }
    this.#render();
  }

  async #remove(selection) {
    const ok = await dialog({
      title: `Borrar «${selection.name}»`,
      message: `Se borra la selección (${formatNumber(selection.sensors.length)} sensores). Los sensores y los trabajos no cambian.`,
      confirm: 'Borrar',
      danger: true,
    });
    if (!ok) {
      return;
    }
    try {
      await api.deleteSelection(selection.id);
    } catch (e) {
      if (e.status !== 404) {
        notify(e.message);
        return;
      }
    }
    this.list = this.list.filter((s) => s.id !== selection.id);
    if (this.active === selection.id) {
      this.#setActive(null); // the ticks stay
    }
    this.#render();
  }

  #replace(selection) {
    this.list = this.list.map((s) => (s.id === selection.id ? selection : s));
  }

  #sort() {
    this.list.sort((a, b) => a.name.localeCompare(b.name, 'es', { sensitivity: 'base' }));
  }

  #render() {
    const current = this.current;
    const dirty = this.dirty;
    const select = document.getElementById('selection-select');
    select.replaceChildren(new Option('— sin guardar —', ''), ...this.list.map((s) => new Option(s.name, s.id)));
    select.value = this.active || '';
    const show = (id, on) => document.getElementById(id).classList.toggle('d-none', !on);
    show('selection-save', dirty);
    show('selection-cancel', dirty);
    show('selection-rename', Boolean(current));
    show('selection-delete', Boolean(current));
    document.getElementById('selection-save-as').disabled = !this.ticked.length;
    this.#renderState(current, dirty);
    this.#renderChips();
    this.#renderList();
  }

  #renderState(current, dirty) {
    const box = document.getElementById('selection-state');
    box.replaceChildren();
    if (!current) {
      return;
    }
    if (dirty) {
      const added = this.ticked.filter((n) => !this.applied.has(n));
      const removed = [...this.applied].filter((n) => !this.ticked.includes(n)).sort();
      box.append(el('div', 'text-warning-emphasis fw-semibold', `Cambios sin guardar en «${current.name}»`));
      if (added.length) {
        box.append(el('div', 'text-body-secondary', `Añadidos: ${added.join(', ')}`));
      }
      if (removed.length) {
        box.append(el('div', 'text-body-secondary', `Quitados: ${removed.join(', ')}`));
      }
      const changed = this.#filterChanges().map((n) => `${n} (${this.tickedFilters[n] ? filterLabel(n, this.tickedFilters[n]) : 'sin filtro'})`);
      if (changed.length) {
        box.append(el('div', 'text-body-secondary', `Filtro cambiado: ${changed.join(', ')}`));
      }
    }
    const tickable = this.picker.tickable();
    const missing = current.sensors.filter((n) => !tickable.has(n));
    const noFilter = current.sensors.filter((n) => tickable.has(n) && !this.#canTick(current, n) && !this.ticked.includes(n));
    if (missing.length) {
      box.append(el('div', 'text-body-secondary',
        `No están en este proyecto o no tienen screening: ${missing.join(', ')}. Se conservan en la selección al guardar.`));
    }
    if (noFilter.length) {
      box.append(el('div', 'text-warning-emphasis',
        `Sin marcar porque a este proyecto le falta su filtro o lo tiene con errores: ${noFilter.map((n) => `${n} (falta el filtro ${current.filters[n]})`).join(', ')}.`));
    }
  }

  #renderChips() {
    const list = document.getElementById('chosen-list');
    list.replaceChildren(...this.ticked.map((name) => {
      const filter = this.tickedFilters[name];
      const changed = this.current && (!this.applied.has(name) || (filter || null) !== (this.appliedFilters[name] || null));
      const chip = el('span', `sensor-chip${changed ? ' sensor-chip-added' : ''}`, filter ? `${name} · ${filterLabel(name, filter)}` : name);
      if (filter) {
        chip.title = `Con el filtro ${filter}`;
      }
      const close = el('button', 'btn-close');
      close.type = 'button';
      close.title = 'Quitar';
      close.setAttribute('aria-label', `Quitar ${name}`);
      close.addEventListener('click', () => this.picker.deselect(name));
      chip.append(close);
      return chip;
    }));
    document.getElementById('chosen-count').textContent = formatNumber(this.ticked.length);
    document.getElementById('chosen-empty').classList.toggle('d-none', this.ticked.length > 0);
    document.getElementById('sensor-clear').disabled = !this.ticked.length;
  }

  #renderList() {
    document.getElementById('selections-badge').textContent = formatNumber(this.list.length);
    const box = document.getElementById('selections-list');
    if (!this.list.length) {
      box.replaceChildren(el('div', 'list-group-item text-body-secondary small',
        'Todavía no hay selecciones. Marca sensores en «Sensores y cálculo» y pulsa «Guardar como selección…», o «Nueva» aquí.'));
      return;
    }
    box.replaceChildren(...this.list.map((s) => {
      const item = el('div', `list-group-item${s.id === this.active ? ' list-group-item-primary' : ''}`);
      const head = el('div', 'd-flex align-items-center gap-2 flex-wrap');
      const title = el('div', 'me-auto');
      title.append(el('strong', '', s.name), ' ',
        el('span', 'small text-body-secondary', `${formatNumber(s.sensors.length)} ${s.sensors.length === 1 ? 'sensor' : 'sensores'}`));
      if (s.id === this.active) {
        title.append(' ', el('span', 'badge text-bg-primary', this.dirty ? 'en uso · cambios sin guardar' : 'en uso'));
      }
      head.append(title,
        button('Usar', 'primary', `Marcar los sensores de «${s.name}»`, () => this.#use(s)),
        button('Renombrar', 'secondary', `Renombrar «${s.name}»`, () => this.#rename(s)),
        button('Borrar', 'danger', `Borrar «${s.name}»`, () => this.#remove(s)));
      const sensors = el('div', 'd-flex flex-wrap gap-1 mt-1');
      sensors.append(...(s.sensors.length ? s.sensors.map((n) => el('span', 'sensor-chip', s.filters?.[n] ? `${n} · ${filterLabel(n, s.filters[n])}` : n))
        : [el('span', 'small text-body-secondary', 'Sin sensores')]));
      item.append(head, sensors);
      return item;
    }));
  }
}

function el(tag, className, text) {
  const node = document.createElement(tag);
  node.className = className;
  if (text !== undefined) {
    node.textContent = text;
  }
  return node;
}

function button(text, kind, label, action) {
  const b = el('button', `btn btn-sm btn-outline-${kind}`, text);
  b.type = 'button';
  b.setAttribute('aria-label', label);
  b.addEventListener('click', action);
  return b;
}

function sameSet(list, set) {
  return list.length === set.size && list.every((n) => set.has(n));
}
