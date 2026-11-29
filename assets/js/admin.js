// Operator page: PIN sign-in (rate-limited server-side) and photo moderation.
import { adminLogin, adminLogout, adminListPhotos, adminDeletePhoto, describeError } from './api.js';
import { $, h, setFieldError, setBusy, errorBox, emptyState, spinnerBlock, confirmDialog, announce } from './ui.js';

const sections = { checking: $('#checking'), unreachable: $('#unreachable'), signedOut: $('#signin'), signedIn: $('#panel') };
const toolbar = $('#toolbar');
const slot = $('#list-slot');
const notice = $('#admin-notice');
const countEl = $('#count');

let status = 'checking';
let photos = [];
let expired = false;

function setStatus(next) {
  status = next;
  for (const [key, el] of Object.entries(sections)) el.hidden = key !== next;
  toolbar.hidden = next !== 'signedIn';
  if (next !== 'signedIn') countEl.textContent = '';
}

/* ------------------------------ Photo list ------------------------------ */
const formatBytes = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const cell = (label, ...content) => h('td', { 'data-label': label }, ...content);

function photoTable(list) {
  return h('table', { class: 'table' },
    h('caption', { class: 'sr-only' }, 'Uploaded photos, newest first'),
    h('thead', {}, h('tr', {}, ...['Photo', 'Visitor', 'Uploaded', 'Size', 'Type', 'Actions'].map((t) => h('th', { scope: 'col' }, t)))),
    h('tbody', {}, ...list.map((p) => h('tr', {},
      cell('Photo', h('img', { src: p.url, alt: `Photo ${p.id}`, loading: 'lazy' })),
      cell('Visitor', p.visitorName),
      cell('Uploaded', new Date(p.uploadedAt).toLocaleString()),
      cell('Size', formatBytes(p.bytes)),
      cell('Type', p.mime.replace('image/', '')),
      cell('Actions', h('button', {
        type: 'button', class: 'btn btn--danger',
        'aria-label': `Delete photo ${p.id} from ${p.visitorName}`,
        onclick: (e) => deletePhoto(p, e.currentTarget),
      }, 'Delete'))))));
}

function renderList(state, err) {
  if (state === 'loading') { slot.replaceChildren(spinnerBlock('Loading photos…')); return; }
  if (state === 'error') { slot.replaceChildren(errorBox(describeError(err), () => loadPhotos())); return; }
  countEl.textContent = `${photos.length} photo${photos.length === 1 ? '' : 's'}`;
  slot.replaceChildren(photos.length
    ? photoTable(photos)
    : emptyState({ title: 'No photos uploaded yet', message: 'Photos appear here as visitors upload them.' }));
}

async function loadPhotos({ silent = false } = {}) {
  if (!silent && status === 'signedIn') renderList('loading');
  try {
    ({ photos } = await adminListPhotos());
    setStatus('signedIn');
    renderList();
  } catch (err) {
    if (err.status === 401) {
      expired = status === 'signedIn';
      showSignin();
    } else if (status !== 'signedIn') {
      sections.unreachable.replaceChildren(errorBox(describeError(err), start));
      setStatus('unreachable');
    } else {
      renderList('error', err);
    }
  }
}

async function deletePhoto(photo, button) {
  const ok = await confirmDialog({
    title: 'Delete this photo?',
    message: `The photo from ${photo.visitorName} is removed permanently, including the file.`,
    confirmLabel: 'Delete',
  });
  if (!ok) return;
  setBusy(button, true, 'Deleting…');
  try {
    await adminDeletePhoto(photo.id);
    notice.textContent = 'Photo deleted.';
    announce('Photo deleted.');
    await loadPhotos({ silent: true });
  } catch (err) {
    if (err.status === 401) { expired = true; showSignin(); }
    else if (err.status === 404) { notice.textContent = 'That photo was already deleted.'; await loadPhotos({ silent: true }); }
    else { setBusy(button, false); notice.textContent = describeError(err); }
  }
}

$('#refresh').addEventListener('click', () => { notice.textContent = ''; loadPhotos(); });
$('#logout').addEventListener('click', async () => {
  try { await adminLogout(); } catch { /* cookie expires on its own */ }
  photos = [];
  expired = false;
  showSignin();
});

/* ------------------------------- Sign-in ------------------------------- */
const signinForm = $('#signin-form');
const pinIn = $('#pin');
const signinBtn = $('#signin-btn');
const signinNotice = $('#signin-notice');
const lockMessage = $('#lock-message');
const countdown = $('#countdown');
let locked = false;

function showSignin() {
  setStatus('signedOut');
  signinNotice.hidden = !expired;
  signinNotice.textContent = expired ? 'Your session expired. Please sign in again.' : '';
  pinIn.value = '';
  setFieldError(pinIn, null);
  if (!locked) pinIn.focus();
}

function lockFor(seconds) {
  locked = true;
  pinIn.disabled = true;
  signinBtn.disabled = true;
  lockMessage.hidden = false;
  let left = seconds;
  const tick = () => {
    countdown.textContent = `${String(Math.floor(left / 60)).padStart(2, '0')}:${String(left % 60).padStart(2, '0')}`;
    if (left <= 0) {
      locked = false;
      pinIn.disabled = false;
      signinBtn.disabled = false;
      lockMessage.hidden = true;
      announce('You can try again now.');
      pinIn.focus();
      return;
    }
    left -= 1;
    setTimeout(tick, 1000);
  };
  tick();
}

signinForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (locked) return;
  const pin = pinIn.value;
  if (!pin) { setFieldError(pinIn, 'Enter the operator PIN.'); pinIn.focus(); return; }
  setFieldError(pinIn, null);
  setBusy(signinBtn, true, 'Signing in…');
  try {
    await adminLogin(pin);
    expired = false;
    pinIn.value = '';
    await loadPhotos();
  } catch (err) {
    if (err.status === 401) { setFieldError(pinIn, 'Incorrect PIN.'); pinIn.value = ''; pinIn.focus(); }
    else if (err.status === 429) lockFor(err.retryAfter ?? 60);
    else setFieldError(pinIn, describeError(err));
  } finally {
    setBusy(signinBtn, false);
    if (locked) signinBtn.disabled = true;
  }
});
pinIn.addEventListener('input', () => setFieldError(pinIn, null));

/* ------------------------------- Start up ------------------------------- */
function start() {
  setStatus('checking');
  loadPhotos();   // a 401 here simply means "not signed in yet"
}
start();
