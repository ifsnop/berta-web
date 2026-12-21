// Bootstrap modals that return a promise: a confirmation, or a few fields (text, number or a list of options).

let modal = null;

function build() {
  const root = document.createElement('div');
  root.className = 'modal fade';
  root.tabIndex = -1;
  root.setAttribute('aria-hidden', 'true');
  root.innerHTML = `
    <div class="modal-dialog">
      <form class="modal-content" novalidate>
        <div class="modal-header">
          <h2 class="modal-title h5"></h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body"></div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" data-role="dismiss"></button>
          <button type="submit" class="btn"></button>
        </div>
      </form>
    </div>`;
  document.body.append(root);
  // Never a native submit (it would reload the page), even while the modal is closing and no dialog listens.
  root.querySelector('form').addEventListener('submit', (e) => e.preventDefault());
  return { root, instance: new bootstrap.Modal(root) };
}

/**
 * Shows a modal and resolves with the answer: true for a confirmation, the field values for a form, null if closed.
 *
 * @param {object} options
 * @param {string} options.title
 * @param {string} [options.message] plain text above the fields
 * @param {string[]} [options.items] plain-text lines shown as a scrollable list under the message
 * @param {{name: string, label: string, value?: string, help?: string, required?: boolean, type?: string,
 *   attributes?: Object<string, string>, options?: {value: string, label: string}[]}[]} [options.fields] with options, a
 *   drop-down; otherwise an input of that type (text), with those attributes (min, max, step)
 * @param {string} options.confirm text of the main button
 * @param {string} [options.dismiss] text of the button that closes without doing anything
 * @param {boolean} [options.danger] red main button
 * @param {function(object): (string|null)} [options.validate] returns a problem to show, or null
 */
export function dialog({ title, message = '', items = [], fields = [], confirm, dismiss = 'Cancelar', danger = false, validate = () => null }) {
  modal = modal || build();
  const { root, instance } = modal;
  const form = root.querySelector('form');
  const body = root.querySelector('.modal-body');
  const submit = root.querySelector('[type=submit]');
  root.querySelector('.modal-title').textContent = title;
  submit.textContent = confirm;
  root.querySelector('[data-role=dismiss]').textContent = dismiss;
  submit.className = `btn btn-${danger ? 'danger' : 'primary'}`;
  body.replaceChildren();
  if (message) {
    const p = document.createElement('p');
    p.className = fields.length ? 'mb-3' : 'mb-0';
    p.textContent = message;
    body.append(p);
  }
  if (items.length) {
    const list = document.createElement('ul');
    list.className = 'small border rounded py-2 mb-0 dialog-items';
    for (const text of items) {
      const li = document.createElement('li');
      li.textContent = text;
      list.append(li);
    }
    body.append(list);
  }
  const inputs = {};
  for (const f of fields) {
    const id = `dialog-${f.name}`;
    const group = document.createElement('div');
    group.className = 'mb-3';
    const label = document.createElement('label');
    label.className = 'form-label';
    label.htmlFor = id;
    label.textContent = f.label;
    const input = document.createElement(f.options ? 'select' : 'input');
    input.className = f.options ? 'form-select' : 'form-control';
    input.id = id;
    if (f.options) {
      input.append(...f.options.map((o) => new Option(o.label, o.value)));
    } else {
      input.type = f.type || 'text';
    }
    for (const [name, value] of Object.entries(f.attributes || {})) {
      input.setAttribute(name, value);
    }
    input.value = f.value || '';
    input.autocomplete = 'off';
    if (f.required) {
      input.required = true;
    }
    group.append(label, input);
    if (f.help) {
      const help = document.createElement('div');
      help.className = 'form-text';
      help.textContent = f.help;
      group.append(help);
    }
    body.append(group);
    inputs[f.name] = input;
  }
  const problem = document.createElement('div');
  problem.className = 'text-danger small';
  problem.setAttribute('aria-live', 'polite');
  body.append(problem);

  const values = () => Object.fromEntries(Object.entries(inputs).map(([k, i]) => [k, i.value.trim()]));
  return new Promise((resolve) => {
    let answer = null;
    const onSubmit = (e) => {
      e.preventDefault();
      const text = validate(values());
      problem.textContent = text || '';
      if (text) {
        return;
      }
      answer = fields.length ? values() : true;
      instance.hide();
    };
    const onShown = () => {
      const first = fields.length ? inputs[fields[0].name] : submit;
      first.focus();
      first.select?.();
    };
    const onHidden = () => {
      form.removeEventListener('submit', onSubmit);
      root.removeEventListener('shown.bs.modal', onShown);
      root.removeEventListener('hidden.bs.modal', onHidden);
      resolve(answer);
    };
    form.addEventListener('submit', onSubmit);
    root.addEventListener('shown.bs.modal', onShown);
    root.addEventListener('hidden.bs.modal', onHidden);
    instance.show();
  });
}

/** Valid project and sensor names: the server's pattern (lib/Names.php). */
export const NAME_PATTERN = /^[a-z0-9][a-z0-9_.-]{0,63}$/;
export const NAME_HELP = 'Minúsculas, cifras, punto, guion y guion bajo; empieza por letra o cifra; hasta 64 caracteres.';
