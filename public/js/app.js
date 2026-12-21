// Entry point: loads the configuration, the projects, the saved selections and the current project's sensors, and
// wires the project bar, the sensor picker, the chosen-sensors panel, the calculation form, the job list and the
// tabs together.

import { api, notify } from './api.js';
import { SensorPicker } from './sensors.js';
import { CalculationForm } from './calculation.js';
import { JobList } from './jobs.js';
import { ProjectBar } from './projects.js';
import { KmzPreview } from './preview.js';
import { Selections } from './selections.js';
import { baseMap } from './map.js';

async function start() {
  let config;
  try {
    config = await api.config();
  } catch (e) {
    notify(`No se puede cargar la configuración: ${e.message}`);
    return;
  }
  const showTab = setUpTabs();
  const picker = new SensorPicker((names, filters) => {
    form.setSensors(names, filters);
    selections.setTicked(names, filters);
  });
  const selections = new Selections(picker, showTab);
  const previewClear = document.getElementById('preview-clear');
  const preview = new KmzPreview(baseMap('preview-map'), (shown) => {
    previewClear.classList.toggle('d-none', !shown);
    document.getElementById('preview-hint').classList.toggle('d-none', shown);
  });
  previewClear.addEventListener('click', () => preview.clear());
  const jobs = new JobList(config.poll_ms, (url, title) => preview.show(url, title), config.old_job_days);
  picker.uploadMax = config.upload_max_bytes;
  picker.onReload = { before: () => selections.beforeProjectLoad(), after: () => selections.projectLoaded() };
  const showSensors = async () => {
    selections.beforeProjectLoad();
    try {
      await picker.load(await api.sensors(bar.current), bar.current, bar.readonly);
    } catch (e) {
      notify(`No se pueden cargar los sensores de ${bar.current}: ${e.message}`);
      if (e.status === 404) {
        await bar.load(); // deleted by someone else: back to SASSC
        await picker.load(await api.sensors(bar.current), bar.current, bar.readonly);
      }
    }
    selections.projectLoaded();
  };
  const bar = new ProjectBar(showSensors);
  const form = new CalculationForm(config, () => bar.current, (answer) => jobs.queued(answer));
  jobs.refresh();
  await Promise.all([bar.load(), selections.load()]);
  await showSensors();
  selections.restore();
  picker.fitTicked(); // the page may open on the map, before its sensors were ticked
  // Others may change the projects and selections meanwhile: read them again when the page comes back into view.
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      Promise.all([bar.load(), selections.load()]).then(showSensors);
      jobs.refresh();
    }
  });
}

/**
 * Bootstrap tabs; the one shown is kept in the address (#sensores, #selecciones, #trabajos), so a reload or a link
 * opens it. Only the page's own tabs: those inside the sensor card are SensorPicker's. @return {function(string): void} shows a tab by name
 */
function setUpTabs() {
  const show = (name) => {
    const button = document.getElementById(`tab-${name}`);
    if (button) {
      bootstrap.Tab.getOrCreateInstance(button).show();
    }
  };
  for (const button of document.querySelectorAll('#main-tabs [data-bs-toggle="tab"]')) {
    button.addEventListener('shown.bs.tab', () => history.replaceState(null, '', `#${button.id.slice(4)}`));
  }
  show(location.hash.slice(1));
  window.addEventListener('hashchange', () => show(location.hash.slice(1)));
  return show;
}

start();
