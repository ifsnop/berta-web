// A job's log (BERTA's stderr, log.txt) in a modal: monospace, scrolled to the end, E> lines in red and N> lines
// (warnings) in amber. While the job is queued or running it can be read again ("Actualizar"); "Descargar" saves it.

import { api, notify } from './api.js';

let modal = null;

/**
 * @param {string} id the job
 * @param {string} title what the job is, for the dialog's title
 * @param {function(): boolean} running whether the job is still queued or running (the list is polled meanwhile)
 */
export async function showLog(id, title, running) {
  modal = modal || build();
  const { root, instance } = modal;
  root.querySelector('.modal-title').textContent = `Log de ${title}`;
  const body = root.querySelector('.log-text');
  const note = root.querySelector('.log-note');
  const refresh = root.querySelector('.log-refresh');
  const download = root.querySelector('.log-download');
  let text = '';

  const load = async () => {
    refresh.disabled = true;
    try {
      const answer = await api.jobLog(id);
      text = answer.log;
      fill(body, text);
      note.textContent = answer.truncated ? 'El log es muy largo: se muestra solo su final (1 MB).' : '';
      body.scrollTop = body.scrollHeight;
    } catch (e) {
      notify(e.message);
    }
    refresh.disabled = false;
    refresh.classList.toggle('d-none', !running());
  };
  refresh.onclick = load;
  download.onclick = () => {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
    link.download = `berta-${id}.log.txt`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  };
  fill(body, '');
  note.textContent = 'Cargando…';
  instance.show();
  await load();
}

/** The log's lines, each in its own element, coloured by BERTA's prefix. */
function fill(box, text) {
  const lines = text.replace(/\n$/, '').split('\n');
  if (!text) {
    box.textContent = 'Todavía no hay nada en el log: el trabajo no ha empezado o BERTA no ha escrito nada.';
    box.classList.add('text-body-secondary');
    return;
  }
  box.classList.remove('text-body-secondary');
  box.replaceChildren(...lines.map((line) => {
    const div = document.createElement('div');
    div.textContent = line;
    if (/(^|\s)E>\s/.test(line)) {
      div.className = 'text-danger fw-semibold';
    } else if (/(^|\s)N>\s/.test(line)) {
      div.className = 'text-warning-emphasis';
    }
    return div;
  }));
}

function build() {
  const root = document.createElement('div');
  root.className = 'modal fade';
  root.tabIndex = -1;
  root.setAttribute('aria-hidden', 'true');
  root.innerHTML = `
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title h5"></h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body">
          <div class="log-note small text-body-secondary mb-2" aria-live="polite"></div>
          <div class="log-text font-monospace small" tabindex="0"></div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-sm btn-outline-primary log-refresh">Actualizar</button>
          <button type="button" class="btn btn-sm btn-outline-secondary log-download">Descargar</button>
          <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cerrar</button>
        </div>
      </div>
    </div>`;
  document.body.append(root);
  return { root, instance: new bootstrap.Modal(root) };
}
