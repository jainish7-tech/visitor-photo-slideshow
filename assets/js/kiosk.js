// Kiosk page behaviour: upload flow and "My photos" (view / delete) flow.
import { uploadPhotos, findMyPhotos, deleteMyPhotos, describeError } from './api.js';
import { cleanName, validateVisitor, validateUpload, checkIncomingFiles, fieldErrorsFromApi } from './validation.js';
import { $, h, setFieldError, setBusy, errorBox, photoGrid, confirmDialog, announce } from './ui.js';

const AUTO_RESET_MS = 30_000;   // shared kiosk: clear a finished visit after 30 s
const MANAGE_IDLE_MS = 60_000;  // ... and an idle "My photos" screen after 60 s
const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;

/* ============================ Mobile nav toggle ============================ */
(() => {
  const toggle = $('#nav-toggle');
  const links  = document.querySelector('.app-nav__links');
  if (!toggle || !links) return;
  toggle.addEventListener('click', () => {
    const open = links.classList.toggle('is-open');
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  // Close menu when a nav link is clicked (same-page anchors)
  links.querySelectorAll('a').forEach((a) =>
    a.addEventListener('click', () => {
      links.classList.remove('is-open');
      toggle.setAttribute('aria-expanded', 'false');
    })
  );
})();

/* ============================ Mode switching ============================ */
const uploadView = $('#upload-view');
const manageView = $('#manage-view');
const pageTitle = $('#page-title');
const modeToggle = $('#mode-toggle');
let mode = 'upload';

function setMode(next) {
  mode = next;
  uploadView.hidden = next !== 'upload';
  manageView.hidden = next !== 'manage';
  pageTitle.textContent = next === 'upload' ? 'Share your photos' : 'My photos';
  modeToggle.textContent = next === 'upload' ? 'My photos / delete' : 'Back to upload';
  if (next === 'upload') resetUpload(); else resetManage();
}
modeToggle.addEventListener('click', () => setMode(mode === 'upload' ? 'manage' : 'upload'));

/* ================================ Upload ================================ */
const form = $('#upload-form');
const nameIn = $('#name');
const last4In = $('#last4');
const consentIn = $('#consent');
const chooseBtn = $('#choose-photos');
const photoInput = $('#photo-input');
const thumbs = $('#thumbs');
const thumbsEmpty = $('#thumbs-empty');
const problems = $('#photo-problems');
const summary = $('#form-summary');
const sendError = $('#send-error');
const sendBtn = $('#send-btn');
const successView = $('#success-view');
const fieldInputs = { name: nameIn, last4: last4In, files: chooseBtn, consent: consentIn };

let files = [];
let previewUrls = [];
let busy = false;
let resetTimer = null;

function renderThumbs() {
  previewUrls.forEach((u) => URL.revokeObjectURL(u));
  previewUrls = files.map((f) => URL.createObjectURL(f));
  thumbs.replaceChildren(...files.map((_, i) =>
    h('li', {},
      h('img', { src: previewUrls[i], alt: `Photo ${i + 1} of ${files.length}` }),
      h('button', {
        type: 'button', class: 'thumb-remove', 'aria-label': `Remove photo ${i + 1}`,
        onclick: () => { files.splice(i, 1); renderThumbs(); },
      }, '×'))));
  thumbsEmpty.hidden = files.length > 0;
}

function showProblems(list) {
  problems.replaceChildren(...list.map((p) => h('li', {}, p)));
  problems.hidden = list.length === 0;
}

function showErrors(errors) {
  for (const [key, input] of Object.entries(fieldInputs)) setFieldError(input, errors[key]);
  summary.hidden = !Object.values(errors).some(Boolean);
}

const focusFirstInvalid = () => form.querySelector('[aria-invalid="true"]')?.focus();

function lockForm(locked) {
  form.querySelectorAll('fieldset').forEach((fs) => { fs.disabled = locked; });
  consentIn.disabled = locked;
}

chooseBtn.addEventListener('click', () => photoInput.click());
photoInput.addEventListener('change', () => {
  const { accepted, problems: issues } = checkIncomingFiles(files, [...photoInput.files]);
  files.push(...accepted);
  photoInput.value = '';
  renderThumbs();
  showProblems(issues);
  if (accepted.length) setFieldError(chooseBtn, null);
});
nameIn.addEventListener('input', () => setFieldError(nameIn, null));
last4In.addEventListener('input', () => setFieldError(last4In, null));
consentIn.addEventListener('change', () => setFieldError(consentIn, null));

async function submit() {
  if (busy) return;
  sendError.replaceChildren();
  const values = { name: nameIn.value, last4: last4In.value, files, consent: consentIn.checked };

  // Client check (the server enforces consent again and answers 403 if it is missing).
  const errors = validateUpload(values);
  showErrors(errors);
  if (Object.keys(errors).length) { focusFirstInvalid(); return; }

  busy = true;
  lockForm(true);
  setBusy(sendBtn, true, `Sending ${plural(files.length, 'photo')}…`);
  try {
    const result = await uploadPhotos({
      name: cleanName(values.name), last4: values.last4.trim(), consent: values.consent, files,
    });
    // Keep the just-uploaded photos for the inline preview
    window.__lastUploadedPhotos = (result.photos || []).map((p) => p.filename || p);
    showSuccess(result, values.last4.trim() !== '');
    // Start the live preview immediately after success
    startPreview(window.__lastUploadedPhotos);
  } catch (err) {
    const fieldErrors = fieldErrorsFromApi(err);
    if (Object.keys(fieldErrors).length) {
      showErrors(fieldErrors);
      focusFirstInvalid();
    } else {
      sendError.replaceChildren(errorBox(describeError(err), submit));
    }
  } finally {
    busy = false;
    lockForm(false);
    setBusy(sendBtn, false);
  }
}
form.addEventListener('submit', (e) => { e.preventDefault(); submit(); });

function showSuccess(result, hadLast4) {
  form.hidden = true;
  successView.hidden = false;
  const title = $('#success-title');
  title.textContent = `${result.returning ? 'Welcome back' : 'Thanks'}, ${result.visitorName}!`;
  $('#success-text').textContent =
    `Your photos are queued for the screen. This show has ${plural(result.photos.length, 'photo')}, new ones first.`;
  $('#success-hint').hidden = hadLast4;
  $('#success-grid').replaceChildren(photoGrid(result.photos).element);
  title.focus();
  clearTimeout(resetTimer);
  resetTimer = setTimeout(resetUpload, AUTO_RESET_MS);
}

function resetUpload() {
  clearTimeout(resetTimer);
  stopPreview();                       // NEW: stop preview when resetting
  const preview = $('#latest-slideshow');
  if (preview) preview.hidden = true;  // NEW
  form.reset();
  files = [];
  renderThumbs();
  showProblems([]);
  showErrors({});
  sendError.replaceChildren();
  successView.hidden = true;
  form.hidden = false;
  modeToggle.textContent = mode === 'upload' ? 'My photos / delete' : 'Back to upload';
}

/* ========================= Latest slideshow preview ========================= */
let previewTimer  = null;
let previewSlides = [];
let previewIndex  = 0;

function previewSrc(slide) {
  const name = (typeof slide === 'string')
    ? slide
    : (slide && (slide.filename || slide.url || slide.file)) || '';
  if (!name) return '';
  return (name.startsWith('api/') || name.startsWith('http'))
    ? name
    : 'api/file.php?f=' + encodeURIComponent(name);
}

function renderPreviewSlide() {
  const stage = $('#latest-stage');
  if (!stage || !previewSlides.length) return;
  const src = previewSrc(previewSlides[previewIndex]);
  if (!src) return;

  const current = stage.querySelector('img');
  if (current) {
    current.classList.add('is-fading');
    setTimeout(() => {
      current.src = src;
      current.classList.remove('is-fading');
    }, 200);
  } else {
    stage.innerHTML = '';
    const img = document.createElement('img');
    img.alt = 'Latest slide';
    img.src = src;
    img.addEventListener('error', () => { img.style.visibility = 'hidden'; });
    stage.appendChild(img);
  }
}

function stopPreview() {
  if (previewTimer) { clearInterval(previewTimer); previewTimer = null; }
  previewSlides = [];
  previewIndex = 0;
}

async function startPreview(initialSlides) {
  stopPreview();
  const wrap = $('#latest-slideshow');
  const stage = $('#latest-stage');
  if (!wrap || !stage) return;

  // 1) Show what we just uploaded right away
  if (Array.isArray(initialSlides) && initialSlides.length) {
    previewSlides = initialSlides.slice();
    previewIndex = 0;
    wrap.hidden = false;
    renderPreviewSlide();
  }

  // 2) Then sync with the live feed so it matches the TV
  try {
    const res = await fetch('api/feed.php', { credentials: 'same-origin' });
    if (res.ok) {
      const data = await res.json();
      const job = data && data.job;
      if (job && Array.isArray(job.slides) && job.slides.length) {
        previewSlides = job.slides.slice();
        previewIndex = 0;
        wrap.hidden = false;
        renderPreviewSlide();
        if (previewTimer) clearInterval(previewTimer);
        previewTimer = setInterval(() => {
          if (!previewSlides.length) return;
          previewIndex = (previewIndex + 1) % previewSlides.length;
          renderPreviewSlide();
        }, job.slideMs || 4000);
      }
    }
  } catch (_) { /* preview is best-effort */ }
}

/* ========================= Success-view buttons ========================= */
const addMoreBtn = $('#add-more');
const doneBtn    = $('#done-btn');
const viewSlideBtn = $('#view-slideshow-btn');

if (addMoreBtn) {
  addMoreBtn.addEventListener('click', () => {
    stopPreview();
    const preview = $('#latest-slideshow');
    if (preview) preview.hidden = true;
    clearTimeout(resetTimer);
    files = [];
    consentIn.checked = false;
    renderThumbs();
    successView.hidden = true;
    form.hidden = false;
    chooseBtn.focus();
  });
}
if (doneBtn) {
  doneBtn.addEventListener('click', () => {
    stopPreview();
    resetUpload();
  });
}
if (viewSlideBtn) {
  // It's an <a target="_blank"> already — no JS needed, but keep focus sane.
  viewSlideBtn.addEventListener('click', () => stopPreview());
}

/* ============================ My photos mode ============================ */
const mForm = $('#manage-form');
const mName = $('#m-name');
const mLast4 = $('#m-last4');
const phases = { form: mForm, loading: $('#m-loading'), error: $('#m-error'), empty: $('#m-empty'), results: $('#m-results') };
const deleteBtn = $('#m-delete');
const selectAllBtn = $('#m-select-all');
let phase = 'form';
let grid = null;
let idleTimer = null;

function armIdle() {
  clearTimeout(idleTimer);
  if (phase !== 'form' && phase !== 'loading') idleTimer = setTimeout(() => setMode('upload'), MANAGE_IDLE_MS);
}
['pointerdown', 'keydown'].forEach((ev) => manageView.addEventListener(ev, armIdle));

function showPhase(next) {
  phase = next;
  for (const [key, el] of Object.entries(phases)) el.hidden = key !== next;
  armIdle();
}

function resetManage() {
  clearTimeout(idleTimer);
  mForm.reset();
  setFieldError(mName, null);
  setFieldError(mLast4, null);
  grid = null;
  showPhase('form');
}

function updateSelection() {
  const n = grid.getSelectedIds().length;
  deleteBtn.disabled = n === 0;
  deleteBtn.textContent = `Delete selected (${n})`;
  selectAllBtn.textContent = n === grid.count ? 'Clear selection' : 'Select all';
}

function showResults(list, notice = '') {
  grid = photoGrid(list, { selectable: true, onChange: updateSelection });
  $('#m-grid').replaceChildren(grid.element);
  $('#m-notice').textContent = notice;
  updateSelection();
  showPhase('results');
  const heading = $('#m-results-title');
  heading.tabIndex = -1;
  heading.focus();
}

function showEmpty(title, text) {
  $('#m-empty-title').textContent = title;
  $('#m-empty-text').textContent = text;
  showPhase('empty');
}

function showError(err, retry) {
  phases.error.replaceChildren(errorBox(describeError(err), retry));
  showPhase('error');
}

async function findPhotos() {
  const values = { name: mName.value, last4: mLast4.value };
  const errors = validateVisitor(values, { requireLast4: true });
  setFieldError(mName, errors.name);
  setFieldError(mLast4, errors.last4);
  if (errors.name || errors.last4) { (errors.name ? mName : mLast4).focus(); return; }

  showPhase('loading');
  try {
    const { photos } = await findMyPhotos({ name: cleanName(values.name), last4: values.last4.trim() });
    showResults(photos);
  } catch (err) {
    if (err.status === 404) showEmpty("We couldn't find photos for that name and number", 'Check the spelling and the digits, then try again.');
    else showError(err, findPhotos);
  }
}
mForm.addEventListener('submit', (e) => { e.preventDefault(); findPhotos(); });

selectAllBtn.addEventListener('click', () => grid.setAll(grid.getSelectedIds().length !== grid.count));

deleteBtn.addEventListener('click', async () => {
  const ids = grid.getSelectedIds();
  if (!ids.length) return;
  const ok = await confirmDialog({
    title: `Delete ${plural(ids.length, 'photo')}?`,
    message: "This can't be undone.",
    confirmLabel: 'Delete',
  });
  if (!ok) return;

  const run = async () => {
    showPhase('loading');
    try {
      const { photos } = await deleteMyPhotos({ name: cleanName(mName.value), last4: mLast4.value.trim(), photoIds: ids });
      if (photos.length === 0) {
        showEmpty('All your photos have been deleted', 'Nothing of yours is stored any more.');
      } else {
        showResults(photos, `${plural(ids.length, 'photo')} deleted.`);
        announce(`${plural(ids.length, 'photo')} deleted.`);
      }
    } catch (err) {
      if (err.status === 404) showEmpty('Nothing left to delete', 'Those photos are already gone.');
      else showError(err, run);
    }
  };
  run();
});

$('#m-try-again').addEventListener('click', () => { showPhase('form'); mName.focus(); });
$('#m-empty-done').addEventListener('click', () => setMode('upload'));
$('#m-done').addEventListener('click', () => setMode('upload'));
mName.addEventListener('input', () => setFieldError(mName, null));
mLast4.addEventListener('input', () => setFieldError(mLast4, null));

renderThumbs();