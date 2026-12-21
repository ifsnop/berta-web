// Job list: state, progress, levels in progress, time left, and the actions on each job. Polls api/jobs.php every
// poll_ms while a job is queued or running, and every 30 s otherwise.
//
// Jobs are never deleted automatically (owner's decision): ended jobs older than old_job_days are offered for
// deletion in a notice at the top of the list, and go only after the user confirms the exact list.

import { api, notify, formatNumber, formatLevel } from './api.js';
import { dialog } from './dialog.js';
import { filterLabel } from './filters.js';
import { showLog } from './log.js';

const STATES = {
  queued: { label: 'En cola', badge: 'secondary' },
  running: { label: 'Calculando', badge: 'primary' },
  finished: { label: 'Terminado', badge: 'success' },
  failed: { label: 'Fallido', badge: 'danger' },
  cancelled: { label: 'Cancelado', badge: 'warning' },
};
const IDLE_POLL_MS = 30000;
const dateFormat = new Intl.DateTimeFormat('es-ES', { dateStyle: 'short', timeStyle: 'medium' });

export class JobList {
  /**
   * @param {number} pollMs
   * @param {function(string, string): Promise<void>} onPreview shows a KMZ (url, title) on the map
   * @param {number} oldJobDays ended jobs older than this are offered for deletion (0: never)
   */
  constructor(pollMs, onPreview, oldJobDays = 0) {
    this.pollMs = pollMs;
    this.oldJobDays = oldJobDays;
    this.onPreview = onPreview;
    this.list = document.getElementById('jobs-list');
    this.jobs = new Map(); // id → job and status, as last read
    this.expanded = new Set();
    this.highlighted = null; // id of the job to point out
    this.timer = null;
  }

  async refresh() {
    clearTimeout(this.timer);
    let active = false;
    try {
      const jobs = await api.jobs();
      this.jobs = new Map(jobs.map((j) => [j.id, j]));
      const busy = jobs.filter((j) => j.status.state === 'queued' || j.status.state === 'running').length;
      active = busy > 0;
      const badge = document.getElementById('jobs-badge'); // on the "Trabajos" tab
      badge.textContent = String(busy);
      badge.classList.toggle('d-none', !busy);
      this.#render(jobs);
      document.getElementById('jobs-updated').textContent = `Actualizado ${new Date().toLocaleTimeString('es-ES')}`;
    } catch (e) {
      document.getElementById('jobs-updated').textContent = `Sin conexión: ${e.message}`;
      active = true;
    }
    this.timer = setTimeout(() => this.refresh(), active ? this.pollMs : IDLE_POLL_MS);
  }

  /**
   * Tells the user what came of asking for a calculation. If nothing has changed since the same one was done (or
   * queued), the server answers with that job instead of a new one: it is shown in the list.
   *
   * @param {{id: string, reused: boolean, state: string, created: string}} answer from api/jobs.php
   */
  async queued({ id, reused, state, created }) {
    if (!reused) {
      notify('Cálculo en cola.', 'success');
      this.refresh();
      return;
    }
    const date = dateFormat.format(new Date(created));
    notify({
      finished: `Ya está calculado y nada ha cambiado: es el trabajo del ${date}.`,
      running: `Ese mismo cálculo ya está en marcha: es el trabajo del ${date}.`,
      queued: `Ese mismo cálculo ya está en cola: es el trabajo del ${date}.`,
    }[state], 'info');
    this.highlighted = id;
    const tab = document.getElementById('tab-trabajos');
    const shown = tab.classList.contains('active') ? null
      : new Promise((resolve) => { tab.addEventListener('shown.bs.tab', resolve, { once: true }); });
    bootstrap.Tab.getOrCreateInstance(tab).show();
    await Promise.all([shown, this.refresh()]);
    this.list.querySelector('.job-highlighted')?.scrollIntoView({ block: 'nearest' });
    setTimeout(() => {
      this.highlighted = null;
      this.list.querySelector('.job-highlighted')?.classList.remove('job-highlighted');
    }, 8000);
  }

  #render(jobs) {
    this.list.replaceChildren();
    if (!jobs.length) {
      this.list.append(el('div', 'list-group-item text-body-secondary small', 'Todavía no hay trabajos.'));
      return;
    }
    const old = this.#oldJobs(jobs);
    if (old.length) {
      this.list.append(this.#oldNotice(old));
    }
    for (const { job, status } of jobs) {
      this.list.append(this.#item(job, status));
    }
  }

  #item(job, status) {
    const state = STATES[status.state] || { label: status.state, badge: 'secondary' };
    const item = el('div', `list-group-item${job.id === this.highlighted ? ' job-highlighted' : ''}`);
    const head = el('div', 'd-flex flex-wrap align-items-center gap-2');
    head.append(
      el('span', `badge text-bg-${state.badge}`, state.label),
      el('strong', '', sensorsText(job.sensors, job.filters)),
      el('span', 'badge text-bg-light border', job.project),
      el('span', 'text-body-secondary small', `${stepsText(job.steps)} · ${optionsText(job)}`),
      el('span', 'ms-auto text-body-secondary small', dateFormat.format(new Date(job.created))),
    );
    item.append(head);

    if (status.state === 'running' || (status.levels && status.state !== 'finished')) {
      item.append(progress(status));
    }
    if (status.state === 'running') {
      item.append(...runningLevels(job, status));
    }
    if (status.error) {
      item.append(el('div', 'small text-danger mt-1', status.state === 'failed' ? `Error: ${errorText(status.error)}` : errorText(status.error)));
    }
    if (status.state === 'finished') {
      const took = status.started && status.finished ? ` en ${duration((new Date(status.finished) - new Date(status.started)) / 1000)}` : '';
      item.append(el('div', 'small text-body-secondary mt-1',
        status.kmz.length
          ? `${formatNumber(status.kmz.length)} KMZ, ${size(status.kmz.reduce((t, f) => t + f.size, 0))}${took}`
          : `Sin cobertura en los niveles pedidos: no se ha generado ningún KMZ${took}.`));
    }
    item.append(this.#actions(job, status));
    if (this.expanded.has(job.id) && status.kmz.length) {
      item.append(kmzList(job.id, status.kmz, this.onPreview));
    }
    return item;
  }

  #oldJobs(jobs) {
    if (!(this.oldJobDays > 0)) {
      return [];
    }
    const limit = Date.now() - this.oldJobDays * 86400000;
    return jobs.filter((j) => ENDED.includes(j.status.state) && endedAt(j) < limit);
  }

  #oldNotice(old) {
    const bytes = old.reduce((t, j) => t + jobBytes(j.status), 0);
    const box = el('div', 'list-group-item list-group-item-warning d-flex flex-wrap align-items-center gap-2 small');
    box.append(el('span', 'me-auto',
      `${formatNumber(old.length)} ${old.length === 1 ? 'trabajo terminó' : 'trabajos terminaron'} hace más de ${formatNumber(this.oldJobDays)} días`
      + (bytes ? ` (${size(bytes)} de KMZ)` : '') + '. No se borran solos.'));
    const button = el('button', 'btn btn-sm btn-outline-danger', 'Revisar y borrar…');
    button.type = 'button';
    button.addEventListener('click', () => this.#deleteOld(old));
    box.append(button);
    return box;
  }

  async #deleteOld(old) {
    const ok = await dialog({
      title: `Borrar ${formatNumber(old.length)} ${old.length === 1 ? 'trabajo antiguo' : 'trabajos antiguos'}`,
      message: `Se borran estos trabajos, terminados hace más de ${formatNumber(this.oldJobDays)} días, con todos sus ficheros. No se puede deshacer. Los proyectos no se tocan.`,
      items: old.map((j) => `${dateFormat.format(endedAt(j))} · ${STATES[j.status.state].label} · ${j.job.project} · ${sensorsText(j.job.sensors)}`
        + (jobBytes(j.status) ? ` · ${size(jobBytes(j.status))}` : '')),
      confirm: `Borrar ${formatNumber(old.length)}`,
      danger: true,
    });
    if (!ok) {
      return;
    }
    let deleted = 0;
    const failed = [];
    // Exactly the jobs the user saw and confirmed; the server deletes only ended jobs.
    for (const { job } of old) {
      try {
        await api.removeJob(job.id);
        deleted++;
      } catch (e) {
        if (e.status !== 404) { // already gone: fine
          failed.push(`${job.id}: ${e.message}`);
        }
      }
    }
    notify(`${formatNumber(deleted)} ${deleted === 1 ? 'trabajo borrado' : 'trabajos borrados'}`, 'success');
    if (failed.length) {
      notify(`No se han podido borrar: ${failed.join('; ')}`);
    }
    this.refresh();
  }

  #actions(job, status) {
    const box = el('div', 'd-flex flex-wrap gap-2 mt-2');
    const button = (text, kind, action) => {
      const b = el('button', `btn btn-sm btn-${kind}`, text);
      b.type = 'button';
      b.addEventListener('click', async () => {
        b.disabled = true;
        try {
          await action();
        } catch (e) {
          notify(e.message);
        }
        this.refresh();
      });
      box.append(b);
    };
    if (status.state === 'queued' || status.state === 'running') {
      button('Cancelar', 'outline-danger', async () => {
        if (await dialog({ title: 'Cancelar el cálculo', message: `Se detiene el cálculo de ${sensorsText(job.sensors)}. Se puede relanzar después.`,
          confirm: 'Cancelar el cálculo', dismiss: 'Seguir calculando', danger: true })) {
          await api.removeJob(job.id);
        }
      });
    }
    if (status.state === 'finished' && status.kmz.length) {
      const zip = el('a', 'btn btn-sm btn-primary', 'Descargar ZIP');
      zip.href = api.zipUrl(job.id);
      box.append(zip);
      button(this.expanded.has(job.id) ? 'Ocultar KMZ' : 'Ver KMZ', 'outline-secondary', async () => {
        this.expanded.has(job.id) ? this.expanded.delete(job.id) : this.expanded.add(job.id);
      });
    }
    if (status.state === 'failed' || status.state === 'cancelled') {
      button('Relanzar', 'outline-primary', async () => {
        const { project, sensors, steps, mono, multi, cone, no_legend, grouping, filters } = job;
        const level_first = job.level_first ?? false; // as it ran: jobs from before the option had it off
        await this.queued(await api.enqueue({ project, sensors, steps, mono, multi, cone, no_legend, level_first, grouping, filters }));
      });
    }
    const log = el('button', 'btn btn-sm btn-outline-secondary', 'Ver log');
    log.type = 'button';
    log.title = 'Lo que BERTA escribe mientras calcula';
    log.addEventListener('click', () => showLog(job.id, `${sensorsText(job.sensors, job.filters)} · ${job.project}`,
      () => ['queued', 'running'].includes(this.jobs.get(job.id)?.status.state)));
    box.append(log);
    if (status.state === 'finished' || status.state === 'failed' || status.state === 'cancelled') {
      button('Borrar', 'outline-secondary', async () => {
        if (await dialog({ title: 'Borrar el trabajo', message: `Se borran el trabajo de ${sensorsText(job.sensors)} y sus ficheros.`,
          confirm: 'Borrar', danger: true })) {
          await api.removeJob(job.id);
          this.expanded.delete(job.id);
        }
      });
    }
    return box;
  }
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

/** One line per level in progress, the slowest first, and the time left or why it is not known. */
function runningLevels(job, status) {
  const levels = Object.entries(status.running || {}).sort(([, a], [, b]) => b.elapsed_s - a.elapsed_s);
  const lines = levels.map(([fl, level]) => el('div', `small ${level.slow ? 'text-warning-emphasis' : 'text-body-secondary'}`,
    `${formatLevel(fl)}: ${levelStage(job, level)} · ${duration(level.elapsed_s)}`));
  const slow = levels.filter(([, level]) => level.slow).map(([fl]) => formatLevel(fl));
  if (slow.length) {
    lines.push(el('div', 'small text-warning-emphasis', `${slow.join(', ')} ${slow.length > 1 ? 'tardan' : 'tarda'} mucho más `
      + 'que los demás niveles: no se puede calcular el tiempo que queda. El cálculo sigue en marcha.'));
  } else if (status.eta_s !== null && status.eta_s !== undefined) {
    lines.push(el('div', 'small text-body-secondary', `Quedan ${duration(status.eta_s)}`));
  }
  lines[0]?.classList.add('mt-1');
  return lines;
}

/** What a level is doing: the sensor it is computing or, after the last one, how far it is in combining the radars. */
function levelStage(job, level) {
  if (level.multi) {
    return `combinando los radares, ${Math.round((100 * level.multi.step) / level.multi.steps)} %`;
  }
  return level.sensor ? `${level.sensor} (${level.sensors} de ${job.sensors.length})` : 'empezando';
}

function progress(status) {
  const levels = status.levels || 0;
  const done = (status.done || []).length;
  const percent = levels ? Math.round((100 * done) / levels) : 0;
  const box = el('div', 'd-flex align-items-center gap-2 mt-2');
  const bar = el('div', 'progress flex-grow-1 job-progress');
  bar.setAttribute('role', 'progressbar');
  bar.setAttribute('aria-valuenow', String(percent));
  bar.setAttribute('aria-valuemin', '0');
  bar.setAttribute('aria-valuemax', '100');
  const fill = el('div', `progress-bar${status.state === 'running' ? ' progress-bar-striped progress-bar-animated' : ''}`);
  fill.style.width = `${percent}%`;
  bar.append(fill);
  box.append(bar, el('span', 'small text-body-secondary', levels ? `${done}/${levels} niveles` : 'empezando…'));
  return box;
}

function kmzList(id, files, onPreview) {
  const list = el('ul', 'list-unstyled small mt-2 mb-0 job-kmz border rounded p-2');
  for (const f of files) {
    const li = el('li');
    const a = el('a', '', f.path);
    a.href = api.fileUrl(id, f.path);
    const show = el('button', 'btn btn-link btn-sm p-0 ms-2 align-baseline', 'ver en el mapa');
    show.type = 'button';
    show.addEventListener('click', async () => {
      show.disabled = true;
      try {
        await onPreview(api.fileUrl(id, f.path), f.path);
      } catch (e) {
        notify(`No se puede mostrar ${f.path}: ${e.message}`);
      } finally {
        show.disabled = false;
      }
    });
    li.append(a, ` (${size(f.size)})`, show);
    list.append(li);
  }
  return list;
}

/** The sensors of a job, each with its filter if it had one: "barajas, paracuellos1 (filtro sur)". */
function sensorsText(sensors, filters = {}) {
  const names = sensors.map((n) => (filters?.[n] ? `${n} (filtro ${filterLabel(n, filters[n])})` : n));
  return names.length <= 6 ? names.join(', ') : `${names.slice(0, 5).join(', ')} y ${names.length - 5} más`;
}

function stepsText(s) {
  return s.min === s.max ? formatLevel(s.min) : `${formatLevel(s.min)}–${formatLevel(s.max)} cada ${s.step}`;
}

function optionsText(job) {
  const parts = [];
  if (job.multi) {
    parts.push('multirradar');
  }
  if (job.mono) {
    parts.push(`monorradar por ${job.grouping === 'sensor' ? 'sensor' : 'nivel'}`);
  }
  if (job.cone) {
    parts.push('con cono');
  }
  if (job.multi && !job.no_legend) {
    parts.push('con leyenda');
  }
  if (!job.level_first) { // the default is on; jobs from before the option ran without it
    parts.push('sin nivel primero');
  }
  return parts.join(', ');
}

function errorText(error) {
  return { interrupted: 'interrumpido (el proceso de cálculo se detuvo)', 'worker stopped': 'detenido al parar el servicio de cálculo' }[error] || error;
}

function duration(seconds) {
  const s = Math.max(0, Math.round(seconds));
  if (s < 60) {
    return `${s} s`;
  }
  const m = Math.round(s / 60);
  return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`;
}

const ENDED = ['finished', 'failed', 'cancelled'];

/** When a job ended (or was created, for one that never started). */
function endedAt({ job, status }) {
  return new Date(status.finished || job.created);
}

function jobBytes(status) {
  return (status.kmz || []).reduce((t, f) => t + f.size, 0);
}

function size(bytes) {
  if (bytes < 1024 * 1024) {
    return `${formatNumber(Math.max(1, Math.round(bytes / 1024)))} KB`;
  }
  return `${new Intl.NumberFormat('es-ES', { maximumFractionDigits: 1 }).format(bytes / 1024 / 1024)} MB`;
}
