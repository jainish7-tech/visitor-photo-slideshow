// Display page: polls the feed, plays one visitor's job at a time, then marks it complete.
import { getFeed, advanceFeed } from './api.js';
import { $ } from './ui.js';

const POLL_MS = window.APP_CONFIG.pollIntervalMs;
const MAX_BACKOFF_MS = 30_000;

const stage = $('#stage');
const layers = [...stage.querySelectorAll('.slide')];
const bar = $('#progress-bar');
const chip = $('#status-chip');
const panels = { stage, connecting: $('#connecting'), idle: $('#idle'), error: $('#display-error') };
$('#kiosk-url').textContent = new URL('./', location.href).href;

let loaded = false;          // first feed answer received
let feedError = false;
let playing = null;          // { job }
let finishedId = null;       // job we finished locally; ignore it until the server confirms
let advanceFailing = false;
let failures = 0;
let pollTimer = null;
let slideTimer = null;
let active = 0;              // which of the two image layers is visible

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function render() {
  const view = playing ? 'stage' : feedError ? 'error' : loaded ? 'idle' : 'connecting';
  for (const [key, el] of Object.entries(panels)) el.hidden = key !== view;
  chip.hidden = !(playing && (feedError || advanceFailing));
}

async function poll() {
  clearTimeout(pollTimer);
  try {
    const { job } = await getFeed();
    failures = 0;
    loaded = true;
    feedError = false;
    // Same jobId while playing is ignored; a job we already finished is ignored until advanced.
    if (job && !playing && job.jobId !== finishedId) startJob(job);
  } catch {
    failures += 1;
    feedError = true;
  }
  render();
  pollTimer = setTimeout(poll, failures ? Math.min(POLL_MS * 2 ** failures, MAX_BACKOFF_MS) : POLL_MS);
}

function startJob(job) {
  playing = { job };
  layers.forEach((l) => l.classList.remove('is-active'));
  bar.style.width = '0';
  render();
  showSlide(0);
}

function showSlide(i) {
  const { job } = playing;
  const slide = job.slides[i];
  const next = layers[1 - active];
  clearTimeout(slideTimer);

  const reveal = () => {
    if (playing?.job.jobId !== job.jobId) return;
    next.alt = `Photo ${i + 1} of ${job.slides.length}`;
    next.classList.add('is-active');
    layers[active].classList.remove('is-active');
    active = 1 - active;
    bar.style.width = `${((i + 1) / job.slides.length) * 100}%`;
    slideTimer = setTimeout(() => nextSlide(i), job.slideMs);
    if (job.slides[i + 1]) new Image().src = job.slides[i + 1].url; // preload
  };

  next.onload = reveal;
  next.onerror = () => { if (playing?.job.jobId === job.jobId) nextSlide(i); }; // e.g. photo was deleted
  const same = next.getAttribute('src') === slide.url;
  next.src = slide.url;
  if (same && next.complete && next.naturalWidth > 0) reveal();
}

function nextSlide(i) {
  if (!playing) return;
  if (i + 1 < playing.job.slides.length) showSlide(i + 1);
  else finishJob();
}

function finishJob() {
  const { job } = playing;
  clearTimeout(slideTimer);
  finishedId = job.jobId;
  playing = null;
  render();
  advance(job.jobId);
}

/** Retries until the server accepts, so a finished job is never replayed. */
async function advance(jobId) {
  for (let attempt = 0; ; attempt += 1) {
    try {
      await advanceFeed(jobId);
      advanceFailing = false;
      render();
      poll();                       // look for the next job straight away
      return;
    } catch {
      advanceFailing = true;
      render();
      await sleep(Math.min(1000 * 2 ** attempt, 15_000));
    }
  }
}

$('#retry-now').addEventListener('click', poll);
render();   // show "Connecting…" until the first answer arrives
poll();
