// Entry point: loads the configuration, the projects and the current project's sensors, and wires the project bar,
// the sensor picker, the calculation form and the job list together.

import { api, notify } from './api.js';
import { SensorPicker } from './sensors.js';
import { CalculationForm } from './calculation.js';
import { JobList } from './jobs.js';
import { ProjectBar } from './projects.js';
import { KmzPreview } from './preview.js';

async function start() {
  let config;
  try {
    config = await api.config();
  } catch (e) {
    notify(`No se puede cargar la configuración: ${e.message}`);
    return;
  }
  const picker = new SensorPicker((names) => form.setSensors(names));
  const preview = new KmzPreview(picker.map);
  const jobs = new JobList(config.poll_ms, (url, title) => preview.show(url, title), config.old_job_days);
  picker.uploadMax = config.upload_max_bytes;
  const showSensors = async () => {
    try {
      await picker.load(await api.sensors(bar.current), bar.current, bar.readonly);
    } catch (e) {
      notify(`No se pueden cargar los sensores de ${bar.current}: ${e.message}`);
      if (e.status === 404) {
        await bar.load(); // deleted by someone else: back to SASSC
        await picker.load(await api.sensors(bar.current), bar.current, bar.readonly);
      }
    }
  };
  const bar = new ProjectBar(showSensors);
  const form = new CalculationForm(config, () => bar.current, () => jobs.refresh());
  jobs.refresh();
  await bar.load();
  await showSensors();
  // Others may change the project meanwhile: read the sensors again when the page comes back into view.
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      bar.load().then(showSensors);
      jobs.refresh();
    }
  });
}

start();
