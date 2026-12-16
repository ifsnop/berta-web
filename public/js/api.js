// Calls to the berta-web API, with common error handling.

export class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.status = status;
  }
}

async function request(method, path, body) {
  const options = { method, headers: { Accept: 'application/json' } };
  if (body !== undefined) {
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
    throw new ApiError(data && data.error ? data.error : `Error ${response.status}`, response.status);
  }
  return data;
}

export const api = {
  config: () => request('GET', 'config.php'),
  sensors: (project) => request('GET', `sensors.php?p=${encodeURIComponent(project)}`),
  jobs: () => request('GET', 'jobs.php'),
  enqueue: (job) => request('POST', 'jobs.php', job),
  removeJob: (id) => request('DELETE', `jobs.php?id=${encodeURIComponent(id)}`),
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
