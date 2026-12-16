// Entry point: loads the configuration and the SASSC sensors, and wires the sensor picker, the calculation form and
// the job list together.

import { api, notify } from './api.js';
import { SensorPicker } from './sensors.js';
import { CalculationForm } from './calculation.js';
import { JobList } from './jobs.js';

const project = () => 'SASSC'; // phase 3 adds the project selector

async function start() {
  let config;
  try {
    config = await api.config();
  } catch (e) {
    notify(`No se puede cargar la configuración: ${e.message}`);
    return;
  }
  const jobs = new JobList(config.poll_ms);
  const form = new CalculationForm(config, project, () => jobs.refresh());
  const picker = new SensorPicker((names) => form.setSensors(names));
  jobs.refresh();
  try {
    await picker.load(await api.sensors(project()));
  } catch (e) {
    notify(`No se pueden cargar los sensores: ${e.message}`);
  }
}

start();
