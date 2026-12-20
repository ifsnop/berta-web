// Dialog to manage a sensor's coverage filters (BERTA's docs/filters.md): list, add, edit (a table of sectors or the
// file's text) and delete. BERTA checks a filter before it is saved; its message is shown as it comes. A change to a
// SASSC sensor's filter copies the sensor into the project first, as changing its range does (the server does it).

import { api, notify, formatNumber } from './api.js';

const FIELDS = [
  { key: 'rho_ini_nm', label: 'rho inicial', unit: 'NM' },
  { key: 'rho_fin_nm', label: 'rho final', unit: 'NM' },
  { key: 'theta_ini', label: 'theta inicial', unit: '°' },
  { key: 'theta_fin', label: 'theta final', unit: '°' },
  { key: 'fl_ini', label: 'FL inicial', unit: '' },
  { key: 'fl_fin', label: 'FL final', unit: '' },
];
const LABEL_PATTERN = /^[A-Za-z0-9_-]*$/;

let modal = null;

/** The part of a filter's name shown to users: "sur" for x.filter-sur, "principal" for x.filter. */
export function filterLabel(sensor, name) {
  const label = name.slice(sensor.length).replace(/^\.filter-?/, '');
  return label || 'principal';
}

/**
 * Opens the dialog for one sensor.
 *
 * @param {object} options
 * @param {string} options.project
 * @param {object} options.sensor a sensor of api/sensors.php
 * @param {function(object[]): Promise<void>} options.onChanged called with the project's new sensor list
 */
export function manageFilters({ project, sensor, onChanged }) {
  modal = modal || build();
  const view = new FilterDialog(modal, project, sensor, onChanged);
  view.showList();
  modal.instance.show();
}

function build() {
  const root = document.createElement('div');
  root.className = 'modal fade';
  root.tabIndex = -1;
  root.setAttribute('aria-hidden', 'true');
  root.innerHTML = `
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title h5"></h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body"></div>
        <div class="modal-footer"></div>
      </div>
    </div>`;
  document.body.append(root);
  return { root, instance: new bootstrap.Modal(root) };
}

class FilterDialog {
  constructor({ root, instance }, project, sensor, onChanged) {
    this.root = root;
    this.instance = instance;
    this.project = project;
    this.sensor = sensor;
    this.onChanged = onChanged;
    this.body = root.querySelector('.modal-body');
    this.footer = root.querySelector('.modal-footer');
    root.querySelector('.modal-title').textContent = `Filtros de ${sensor.name}`;
  }

  #intro() {
    const box = el('div', 'small text-body-secondary mb-3');
    box.append(el('p', 'mb-1', 'Un filtro quita sectores de la cobertura de este sensor: una distancia oblicua (NM), unos '
      + 'acimuts (grados desde el norte geográfico, en sentido horario) y unos niveles de vuelo. En cada cálculo se usa como '
      + 'mucho un filtro por sensor.'));
    if (this.sensor.origin === 'sassc') {
      box.append(el('p', 'mb-0 text-warning-emphasis', 'Es un sensor de SASSC: al guardar o borrar un filtro, el sensor se '
        + 'copia al proyecto con todos sus filtros, igual que al cambiar su alcance. SASSC no cambia.'));
    }
    return box;
  }

  showList() {
    const filters = this.sensor.filters;
    this.body.replaceChildren(this.#intro());
    if (!filters.length) {
      this.body.append(el('p', 'mb-0', 'Este sensor no tiene filtros.'));
    }
    const list = el('div', 'list-group');
    for (const f of filters) {
      const item = el('div', 'list-group-item d-flex flex-wrap align-items-center gap-2');
      const text = el('div', 'me-auto');
      text.append(el('strong', '', filterLabel(this.sensor.name, f.name)), ' ', el('code', 'small', f.name));
      if (f.error) {
        text.append(el('div', 'small text-danger', `No se puede usar: ${f.error}`));
      } else {
        text.append(el('div', 'small text-body-secondary',
          `${formatNumber(f.sectors.length)} ${f.sectors.length === 1 ? 'sector' : 'sectores'}: ${f.sectors.map(sectorText).join(' · ')}`));
      }
      const actions = el('div', 'd-flex gap-1');
      actions.append(button('Editar', 'outline-secondary', () => this.showEditor(f)),
        button('Borrar', 'outline-danger', (b) => this.#confirmDelete(f, actions, b)));
      item.append(text, actions);
      list.append(item);
    }
    this.body.append(list);
    this.footer.replaceChildren(button('Nuevo filtro', 'primary', () => this.showEditor(null)),
      closeButton('Cerrar'));
  }

  #confirmDelete(filter, actions) {
    const label = filterLabel(this.sensor.name, filter.name);
    actions.replaceChildren(el('span', 'small align-self-center', `¿Borrar «${label}»?`),
      button('Borrar', 'danger', async (b) => {
        b.disabled = true;
        try {
          await this.#changed(await api.deleteFilter(this.project, this.sensor.name, filter.label));
          notify(`Filtro ${filter.name} borrado.`, 'success');
        } catch (e) {
          notify(e.message);
        }
        this.showList();
      }),
      button('No', 'outline-secondary', () => this.showList()));
  }

  async #changed(list) {
    this.sensor = list.find((s) => s.name === this.sensor.name) || this.sensor;
    await this.onChanged(list);
  }

  /** @param {object|null} filter null: a new one */
  async showEditor(filter) {
    let text = '';
    if (filter) {
      try {
        text = (await api.filterText(this.project, this.sensor.name, filter.label)).text;
      } catch (e) {
        notify(e.message);
        return;
      }
    }
    const sectors = filter ? parseSectors(text) : [[0, 0, 0, 360, 0, 400].map(String)];
    const hasComments = /#/.test(text.replace(/^\s*#\s*rho_ini.*$/m, ''));
    this.body.replaceChildren(this.#intro());

    const name = el('input', 'form-control');
    name.id = 'filter-label';
    name.value = filter ? filter.label : '';
    name.autocomplete = 'off';
    const nameBox = el('div', 'mb-3');
    const nameLabel = el('label', 'form-label', 'Nombre');
    nameLabel.htmlFor = name.id;
    const fileName = el('div', 'form-text');
    const showFile = () => {
      fileName.textContent = `Fichero: ${this.sensor.name}.filter${name.value.trim() ? `-${name.value.trim()}` : ''}. `
        + 'Letras sin tilde, cifras, guion y guion bajo. Vacío: el filtro principal del sensor.';
    };
    name.addEventListener('input', showFile);
    showFile();
    nameBox.append(nameLabel, name, fileName);

    const modeBox = el('div', 'btn-group btn-group-sm mb-2');
    modeBox.setAttribute('role', 'group');
    modeBox.setAttribute('aria-label', 'Editar como');
    const tableMode = el('button', 'btn btn-outline-secondary', 'Tabla');
    const textMode = el('button', 'btn btn-outline-secondary', 'Texto del fichero');
    for (const b of [tableMode, textMode]) {
      b.type = 'button';
      modeBox.append(b);
    }
    const warning = el('div', 'small text-warning-emphasis mb-2');
    const tableBox = el('div');
    const area = el('textarea', 'form-control font-monospace');
    area.rows = 10;
    area.spellcheck = false;
    area.setAttribute('aria-label', 'Texto del filtro');
    area.value = text || sectorsToText(sectors);
    const textHelp = el('div', 'form-text', 'Un sector por línea: rho_ini, rho_fin, theta_ini, theta_fin, fl_ini, fl_fin, con '
      + 'punto decimal. «#» empieza un comentario.');
    const textBox = el('div');
    textBox.append(area, textHelp);
    const problem = el('div', 'text-danger small mt-2');
    problem.setAttribute('aria-live', 'polite');

    const rows = el('tbody');
    const addRow = (values = ['', '', '', '', '', '']) => {
      const tr = el('tr');
      values.forEach((v, i) => {
        const td = el('td');
        const input = el('input', 'form-control form-control-sm');
        input.type = 'number';
        input.step = 'any';
        input.min = '0';
        input.value = v;
        input.setAttribute('aria-label', FIELDS[i].label);
        td.append(input);
        tr.append(td);
      });
      const td = el('td');
      td.append(button('✕', 'outline-danger btn-sm', () => tr.remove(), 'Quitar el sector'));
      tr.append(td);
      rows.append(tr);
    };
    const table = el('table', 'table table-sm align-middle mb-1 filter-sectors');
    const head = el('tr');
    for (const f of FIELDS) {
      head.append(el('th', 'small fw-semibold', f.unit ? `${f.label} (${f.unit})` : f.label));
    }
    head.append(el('th', ''));
    const thead = el('thead');
    thead.append(head);
    table.append(thead, rows);
    tableBox.append(table, button('Añadir sector', 'outline-primary btn-sm', () => addRow()),
      el('div', 'form-text', 'rho: distancia oblicua desde la antena, en NM. theta: grados desde el norte geográfico, en sentido '
        + 'horario; si theta inicial es mayor que la final, el sector pasa por el norte (0 y 360 es el círculo completo). FL: '
        + 'ambos incluidos. Lo que queda dentro de un sector se quita de la cobertura.'));

    let mode = null;
    const tableSectors = () => [...rows.children].map((tr) => [...tr.querySelectorAll('input')].map((i) => i.value.trim()));
    const setMode = (next) => {
      if (next === mode) {
        return;
      }
      problem.textContent = '';
      if (next === 'table') {
        const parsed = parseSectors(area.value);
        if (mode === 'text' && parsed === null) {
          problem.textContent = 'El texto no se puede pasar a la tabla: revisa las líneas, o guárdalo como texto.';
          return;
        }
        rows.replaceChildren();
        (parsed || []).forEach((s) => addRow(s));
        if (!rows.children.length) {
          addRow();
        }
        warning.textContent = hasComments ? 'Este filtro tiene comentarios en el fichero: si lo guardas desde la tabla, se pierden.' : '';
      } else {
        if (mode === 'table') {
          area.value = sectorsToText(tableSectors());
        }
        warning.textContent = '';
      }
      mode = next;
      tableBox.classList.toggle('d-none', mode !== 'table');
      textBox.classList.toggle('d-none', mode !== 'text');
      tableMode.classList.toggle('active', mode === 'table');
      textMode.classList.toggle('active', mode === 'text');
    };
    tableMode.addEventListener('click', () => setMode('table'));
    textMode.addEventListener('click', () => setMode('text'));
    // A file with comments opens as text, so nothing is lost unless the user chooses the table.
    setMode(hasComments || (filter && sectors === null) ? 'text' : 'table');

    this.body.append(nameBox, modeBox, warning, tableBox, textBox, problem);
    const save = button('Guardar', 'primary', async (b) => {
      const label = name.value.trim();
      if (!LABEL_PATTERN.test(label)) {
        problem.textContent = 'El nombre solo admite letras sin tilde, cifras, guion y guion bajo.';
        return;
      }
      let content;
      if (mode === 'table') {
        const values = tableSectors();
        if (!values.length || values.some((s) => s.some((v) => v === '' || !Number.isFinite(Number(v))))) {
          problem.textContent = 'Rellena los seis valores de cada sector con números.';
          return;
        }
        content = { sectors: values.map((s) => s.map(Number)) };
      } else {
        content = { text: area.value };
      }
      b.disabled = true;
      problem.textContent = '';
      try {
        const list = filter
          ? await api.replaceFilter(this.project, this.sensor.name, { label, old_label: filter.label, ...content })
          : await api.addFilter(this.project, this.sensor.name, { label, ...content });
        await this.#changed(list);
        notify(`Filtro ${this.sensor.name}.filter${label ? `-${label}` : ''} guardado.`, 'success');
        this.showList();
      } catch (e) {
        problem.textContent = e.status === 409 ? 'Ya hay un filtro con ese nombre.' : e.message;
        b.disabled = false;
      }
    });
    this.footer.replaceChildren(save, button('Volver', 'outline-secondary', () => this.showList()));
    name.focus();
  }
}

/** The sectors of a filter's text as strings (comments and blank lines skipped), or null if a line is not six values. */
function parseSectors(text) {
  const sectors = [];
  for (const raw of text.replace(/^\uFEFF/, '').split(/\r?\n/)) {
    const line = raw.replace(/#.*$/, '').trim();
    if (!line) {
      continue;
    }
    const values = line.split(',').map((v) => v.trim());
    if (values.length !== 6 || values.some((v) => !/^\d+(\.\d+)?$/.test(v))) {
      return null;
    }
    sectors.push(values);
  }
  return sectors;
}

function sectorsToText(sectors) {
  return `# rho_ini, rho_fin (NM), theta_ini, theta_fin (grados), fl_ini, fl_fin\n${(sectors || []).map((s) => s.join(', ')).join('\n')}\n`;
}

/** One sector of BERTA's 'sectores', for people: "0–80 NM, 150°–210°, FL000–FL400". */
export function sectorText(s) {
  return `${formatNumber(s.rho_ini_nm)}–${formatNumber(s.rho_fin_nm)} NM, ${formatNumber(s.theta_ini)}°–${formatNumber(s.theta_fin)}°, `
    + `FL${String(s.fl_ini).padStart(3, '0')}–FL${String(s.fl_fin).padStart(3, '0')}`;
}

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) {
    node.className = className;
  }
  if (text !== undefined) {
    node.textContent = text;
  }
  return node;
}

function button(text, kind, action, label) {
  const b = el('button', `btn btn-sm btn-${kind}`, text);
  b.type = 'button';
  if (label) {
    b.title = label;
    b.setAttribute('aria-label', label);
  }
  b.addEventListener('click', () => action(b));
  return b;
}

function closeButton(text) {
  const b = el('button', 'btn btn-sm btn-outline-secondary', text);
  b.type = 'button';
  b.setAttribute('data-bs-dismiss', 'modal');
  return b;
}
