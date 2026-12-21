// "Nuevo cálculo" form: flight levels, options, grouping and the Calculate button.

import { api, notify, formatNumber } from './api.js';

export class CalculationForm {
  /**
   * @param {object} config from api/config.php
   * @param {function(): string} project current project
   * @param {function(object): void} onQueued called with the answer of api/jobs.php (JobList.queued())
   */
  constructor(config, project, onQueued) {
    this.config = config;
    this.project = project;
    this.onQueued = onQueued;
    this.sensors = [];
    this.el = (id) => document.getElementById(id);
    this.el('step-min').value = config.default_steps.min;
    this.el('step-max').value = config.default_steps.max;
    this.el('step-step').value = config.default_steps.step;
    this.el('opt-grouping').value = config.default_grouping;
    for (const id of ['step-min', 'step-max', 'step-step', 'opt-multi', 'opt-mono', 'opt-cone']) {
      this.el(id).addEventListener('input', () => this.#update());
    }
    this.el('calc-form').addEventListener('submit', (e) => {
      e.preventDefault();
      this.#submit();
    });
    this.#update();
  }

  setSensors(names, filters = {}) {
    this.sensors = names; // shown in the "Sensores elegidos" panel (selections.js)
    this.filters = filters; // sensor → filter file name, for those that have one
    this.#update();
  }

  #steps() {
    const int = (id) => (/^\d+$/.test(this.el(id).value.trim()) ? Number(this.el(id).value) : NaN);
    return { min: int('step-min'), max: int('step-max'), step: int('step-step') };
  }

  #stepsOk(steps) {
    return !Object.values(steps).some(Number.isNaN) && steps.min <= steps.max && steps.max <= this.config.max_level
      && steps.step >= 1;
  }

  /** The request for api/jobs.php, or a reason why there is none. */
  #request() {
    const steps = this.#steps();
    const mono = this.el('opt-mono').checked;
    const multi = this.el('opt-multi').checked;
    if (!this.sensors.length) {
      return { problem: 'Marca al menos un sensor.' };
    }
    if (Object.values(steps).some(Number.isNaN)) {
      return { problem: 'Los niveles deben ser números enteros.' };
    }
    if (steps.min > steps.max || steps.max > this.config.max_level || steps.step < 1) {
      return { problem: `Los niveles deben cumplir 0 ≤ mínimo ≤ máximo ≤ ${this.config.max_level} y paso ≥ 1.` };
    }
    if (!mono && !multi) {
      return { problem: 'Elige monorradar, multirradar o los dos.' };
    }
    if (multi && this.sensors.length < 2) {
      return { problem: 'El multirradar necesita al menos dos sensores.' };
    }
    return {
      request: {
        project: this.project(), sensors: this.sensors, steps, mono, multi,
        cone: this.el('opt-cone').checked, no_legend: this.el('opt-no-legend').checked,
        level_first: this.el('opt-level-first').checked, grouping: this.el('opt-grouping').value,
        ...(Object.keys(this.filters || {}).length ? { filters: this.filters } : {}),
      },
    };
  }

  #update() {
    const { problem } = this.#request();
    this.el('calc-problem').textContent = this.sensors.length ? (problem || '') : '';
    this.el('calc-submit').disabled = Boolean(problem) || this.busy;
    this.el('opt-grouping').disabled = !this.el('opt-mono').checked;
    this.el('opt-no-legend').disabled = !this.el('opt-multi').checked; // only multi-radar KMZ have a legend
    const steps = this.#steps();
    if (this.#stepsOk(steps)) {
      const levels = Math.floor((steps.max - steps.min) / steps.step) + 1;
      this.el('levels-text').textContent = `${formatNumber(levels)} ${levels === 1 ? 'nivel' : 'niveles'}`;
    } else {
      this.el('levels-text').textContent = '';
    }
  }

  async #submit() {
    const { request } = this.#request();
    if (!request) {
      return;
    }
    this.busy = true;
    this.#update();
    try {
      this.onQueued(await api.enqueue(request));
    } catch (e) {
      notify(`No se ha podido encolar: ${e.message}`);
    } finally {
      this.busy = false;
      this.#update();
    }
  }
}
