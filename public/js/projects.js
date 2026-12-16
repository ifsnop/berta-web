// Project bar: selector, and create, rename, reset and delete with confirmation. SASSC is read-only.

import { api, notify } from './api.js';
import { dialog, NAME_PATTERN, NAME_HELP } from './dialog.js';

const STORAGE_KEY = 'berta-web.project';
export const SASSC = 'SASSC';

export class ProjectBar {
  /** @param {function(string): void} onChange called with the newly chosen project */
  constructor(onChange) {
    this.onChange = onChange;
    this.projects = [];
    this.current = localStorage.getItem(STORAGE_KEY) || SASSC;
    this.select = document.getElementById('project-select');
    this.select.addEventListener('change', () => this.choose(this.select.value));
    // Others may have created or deleted projects: list them again before the selector opens.
    this.select.addEventListener('focus', () => this.load());
    const on = (id, action) => document.getElementById(id).addEventListener('click', () => action.call(this));
    on('project-new', this.#create);
    on('project-rename', this.#rename);
    on('project-reset', this.#reset);
    on('project-delete', this.#delete);
  }

  get readonly() {
    return this.current === SASSC;
  }

  get description() {
    return (this.projects.find((p) => p.name === this.current) || {}).description || '';
  }

  /** Reads the project list; falls back to SASSC if the current project no longer exists. */
  async load() {
    try {
      this.projects = await api.projects();
    } catch (e) {
      notify(`No se pueden cargar los proyectos: ${e.message}`);
      return;
    }
    if (!this.projects.some((p) => p.name === this.current)) {
      this.current = SASSC;
      localStorage.setItem(STORAGE_KEY, SASSC);
    }
    this.#render();
  }

  choose(name) {
    this.current = name;
    localStorage.setItem(STORAGE_KEY, name);
    this.#render();
    this.onChange(name);
  }

  #render() {
    const options = this.projects.map((p) => {
      const o = document.createElement('option');
      o.value = p.name;
      o.textContent = p.readonly ? `${p.name} (solo lectura)` : p.name;
      return o;
    });
    this.select.replaceChildren(...options);
    this.select.value = this.current;
    for (const id of ['project-rename', 'project-reset', 'project-delete']) {
      document.getElementById(id).disabled = this.readonly;
    }
    const info = document.getElementById('project-info');
    info.textContent = this.readonly ? 'Los datos de SASSC no se cambian: crea un proyecto para cambiar alcances.' : this.description;
  }

  async #create() {
    const answer = await dialog({
      title: 'Nuevo proyecto',
      message: 'Un proyecto empieza con los sensores de SASSC; los cambios que hagas en él no afectan a SASSC ni a otros proyectos.',
      fields: [
        { name: 'name', label: 'Nombre', help: NAME_HELP, required: true },
        { name: 'description', label: 'Descripción (opcional)' },
      ],
      confirm: 'Crear',
      validate: (v) => validName(v.name),
    });
    if (answer) {
      await this.#call(async () => {
        await api.createProject(answer.name, answer.description);
        await this.load();
        this.choose(answer.name);
        notify(`Proyecto «${answer.name}» creado`, 'success');
      });
    }
  }

  async #rename() {
    const old = this.current;
    const answer = await dialog({
      title: `Renombrar «${old}»`,
      message: 'Los trabajos ya lanzados conservan el nombre anterior.',
      fields: [
        { name: 'name', label: 'Nombre', value: old, help: NAME_HELP, required: true },
        { name: 'description', label: 'Descripción', value: this.description },
      ],
      confirm: 'Guardar',
      validate: (v) => validName(v.name),
    });
    if (answer) {
      await this.#call(async () => {
        await api.updateProject(old, answer.name, answer.description);
        await this.load();
        this.choose(answer.name);
      });
    }
  }

  async #reset() {
    const ok = await dialog({
      title: `Restablecer «${this.current}»`,
      message: 'Se borran todos los sensores propios del proyecto (alcances cambiados y screenings subidos) y vuelve a tener exactamente los de SASSC. Los trabajos ya lanzados no cambian.',
      confirm: 'Restablecer',
      danger: true,
    });
    if (ok) {
      await this.#call(async () => {
        await api.resetProject(this.current);
        this.onChange(this.current);
        notify(`Proyecto «${this.current}» restablecido`, 'success');
      });
    }
  }

  async #delete() {
    const name = this.current;
    const ok = await dialog({
      title: `Borrar «${name}»`,
      message: 'Se borra el proyecto con todos sus sensores. Los trabajos ya lanzados terminan igual y sus resultados se conservan.',
      confirm: 'Borrar proyecto',
      danger: true,
    });
    if (ok) {
      await this.#call(async () => {
        await api.deleteProject(name);
        await this.load();
        this.choose(SASSC);
        notify(`Proyecto «${name}» borrado`, 'success');
      });
    }
  }

  async #call(action) {
    try {
      await action();
    } catch (e) {
      notify(e.message);
      await this.load();
    }
  }
}

function validName(name) {
  if (!NAME_PATTERN.test(name)) {
    return `Nombre no válido. ${NAME_HELP}`;
  }
  return name.toLowerCase() === 'sassc' ? '«sassc» está reservado para los datos de SASSC.' : null;
}
