// Calls to the berta-web API, with common error handling.

export class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.status = status;
  }
}

async function request(method, path, body) {
  const options = { method, headers: { Accept: 'application/json' } };
  if (body instanceof FormData) {
    options.body = body; // the browser sets the multipart Content-Type
  } else if (body !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(body);
  }
  let response;
  try {
    response = await fetch(`api/${path}`, options);
  } catch (e) {
    throw new ApiError('No se puede conectar con el servidor', 0);
  }
  let data = null;
  try {
    data = await response.json();
  } catch (e) {
    // not JSON: handled below
  }
  if (!response.ok) {
    const error = new ApiError(data && data.error ? data.error : `Error ${response.status}`, response.status);
    error.data = data;
    throw error;
  }
  return data;
}

const filterPath = (project, sensor) => `filters.php?p=${encodeURIComponent(project)}&s=${encodeURIComponent(sensor)}`;
const sensorPath = (project, sensor) => `sensors.php?p=${encodeURIComponent(project)}&s=${encodeURIComponent(sensor)}`;

export const api = {
  config: () => request('GET', 'config.php'),
  sensors: (project) => request('GET', `sensors.php?p=${encodeURIComponent(project)}`),
  jobs: () => request('GET', 'jobs.php'),
  enqueue: (job) => request('POST', 'jobs.php', job),
  removeJob: (id) => request('DELETE', `jobs.php?id=${encodeURIComponent(id)}`),
  jobLog: (id) => request('GET', `jobs.php?id=${encodeURIComponent(id)}&log=1`),
  projects: () => request('GET', 'projects.php'),
  createProject: (name, description) => request('POST', 'projects.php', { name, description }),
  updateProject: (project, name, description) => request('PATCH', `projects.php?p=${encodeURIComponent(project)}`, { name, description }),
  resetProject: (project) => request('POST', `projects.php?p=${encodeURIComponent(project)}&action=reset`),
  deleteProject: (project) => request('DELETE', `projects.php?p=${encodeURIComponent(project)}`),
  /** @param {{range_nm?: number, cone_deg?: number, type?: string, usage?: string}} changes */
  editSensor: (project, sensor, changes) => request('PATCH', sensorPath(project, sensor), changes),
  renameSensor: (project, sensor, name) => request('PATCH', sensorPath(project, sensor), { name }),
  uploadScreening: (project, file, replace = false) => {
    const form = new FormData();
    form.append('screening', file);
    return request('POST', `sensors.php?p=${encodeURIComponent(project)}${replace ? '&replace=1' : ''}`, form);
  },
  deleteSensor: (project, sensor) => request('DELETE', sensorPath(project, sensor)),
  addFilter: (project, sensor, filter) => request('POST', filterPath(project, sensor), filter),
  replaceFilter: (project, sensor, filter) => request('PUT', filterPath(project, sensor), filter),
  deleteFilter: (project, sensor, label) => request('DELETE', `${filterPath(project, sensor)}&label=${encodeURIComponent(label)}`),
  selections: () => request('GET', 'selections.php'),
  createSelection: (name, sensors, filters = {}) => request('POST', 'selections.php', { name, sensors, filters }),
  updateSelection: (id, changes) => request('PATCH', `selections.php?id=${encodeURIComponent(id)}`, changes),
  deleteSelection: (id) => request('DELETE', `selections.php?id=${encodeURIComponent(id)}`),
  zipUrl: (id) => `api/download.php?id=${encodeURIComponent(id)}`,
  fileUrl: (id, path) => `api/download.php?id=${encodeURIComponent(id)}&f=${encodeURIComponent(path)}`,
};

/** Shows a dismissible message in the corner. kind: success, danger, warning, info. */
export function notify(message, kind = 'danger') {
  const box = document.createElement('div');
  box.className = `alert alert-${kind} alert-dismissible fade show shadow-sm`;
  box.setAttribute('role', 'alert');
  box.textContent = message;
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'btn-close';
  close.setAttribute('data-bs-dismiss', 'alert');
  close.setAttribute('aria-label', 'Cerrar');
  box.append(close);
  document.getElementById('alerts').append(box);
  setTimeout(() => box.remove(), kind === 'danger' ? 12000 : 5000);
}

const numberFormat = new Intl.NumberFormat('es-ES');
export const formatNumber = (n) => numberFormat.format(n);
export const formatLevel = (fl) => `FL${String(fl).padStart(3, '0')}`;
