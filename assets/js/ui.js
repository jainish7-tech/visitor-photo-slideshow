// Small reusable UI helpers (the "components" of the vanilla front end).

export const $ = (sel, root = document) => root.querySelector(sel);

/** Tiny element builder: h('button', {class: 'btn', onclick: fn}, 'Label') */
export function h(tag, props = {}, ...children) {
  const el = document.createElement(tag);
  for (const [key, value] of Object.entries(props)) {
    if (value == null || value === false) continue;
    if (key.startsWith('on')) el.addEventListener(key.slice(2).toLowerCase(), value);
    else el.setAttribute(key, value === true ? '' : value);
  }
  for (const child of children.flat()) {
    if (child == null || child === false) continue;
    el.append(child.nodeType ? child : document.createTextNode(String(child)));
  }
  return el;
}

/** Polite screen-reader announcement. */
export function announce(message) {
  const live = document.getElementById('live');
  if (!live) return;
  live.textContent = '';
  setTimeout(() => { live.textContent = message; }, 50);
}

/** Shows or clears an inline error for an input/button whose error slot is "<id>-error". */
export function setFieldError(input, message) {
  const slot = document.getElementById(`${input.id}-error`);
  if (message) {
    input.setAttribute('aria-invalid', 'true');
    slot.textContent = message;
    slot.hidden = false;
  } else {
    input.removeAttribute('aria-invalid');
    slot.textContent = '';
    slot.hidden = true;
  }
}

export function setBusy(button, busy, label) {
  if (busy) {
    button.dataset.label = button.textContent;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.replaceChildren(h('span', { class: 'spinner', 'aria-hidden': 'true' }), label ?? button.dataset.label);
  } else {
    button.disabled = false;
    button.removeAttribute('aria-busy');
    if (button.dataset.label) button.textContent = button.dataset.label;
  }
}

export const spinnerBlock = (label) =>
  h('div', { class: 'spinner-block', role: 'status' },
    h('span', { class: 'spinner', 'aria-hidden': 'true' }), h('span', {}, label));

export const errorBox = (message, onRetry, retryLabel = 'Try again') =>
  h('div', { class: 'error-box', role: 'alert' },
    h('p', {}, message),
    onRetry && h('button', { type: 'button', class: 'btn btn--secondary', onclick: onRetry }, retryLabel));

export const emptyState = ({ title, message, actions = [] }) =>
  h('div', { class: 'empty' },
    h('p', { class: 'empty__title' }, title),
    message && h('p', {}, message),
    actions.length > 0 && h('div', { class: 'row' }, ...actions));

/** Responsive photo grid; with selectable:true each photo gets a checkbox. */
export function photoGrid(photos, { selectable = false, onChange } = {}) {
  const boxes = [];
  const items = photos.map((p, i) => {
    const children = [h('img', { src: p.url, alt: `Photo ${i + 1} of ${photos.length}`, loading: 'lazy' })];
    if (selectable) {
      const box = h('input', {
        type: 'checkbox', value: String(p.id),
        'aria-label': `Select photo ${i + 1} of ${photos.length}`,
        onchange: () => onChange?.(),
      });
      boxes.push(box);
      children.unshift(box);
    }
    if (p.isNew) children.push(h('span', { class: 'badge' }, 'New'));
    return h('li', {}, h(selectable ? 'label' : 'div', { class: 'photo-card' }, ...children));
  });
  return {
    element: h('ul', { class: 'photo-grid' }, ...items),
    count: photos.length,
    getSelectedIds: () => boxes.filter((b) => b.checked).map((b) => Number(b.value)),
    setAll: (checked) => { boxes.forEach((b) => { b.checked = checked; }); onChange?.(); },
  };
}

/** Accessible confirmation (native <dialog>: focus trap, Esc to cancel, focus returns). */
export function confirmDialog({ title, message, confirmLabel = 'Delete', cancelLabel = 'Cancel' }) {
  return new Promise((resolve) => {
    const done = (answer) => { dialog.close(); dialog.remove(); resolve(answer); };
    const dialog = h('dialog', { class: 'dialog', 'aria-labelledby': 'dialog-title', oncancel: (e) => { e.preventDefault(); done(false); } },
      h('h2', { id: 'dialog-title' }, title),
      h('p', {}, message),
      h('div', { class: 'row' },
        h('button', { type: 'button', class: 'btn btn--ghost', onclick: () => done(false) }, cancelLabel),
        h('button', { type: 'button', class: 'btn btn--danger', onclick: () => done(true) }, confirmLabel)));
    document.body.append(dialog);
    dialog.showModal();
  });
}
