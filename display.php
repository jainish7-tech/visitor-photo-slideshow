<?php
// Display page: full-screen slideshow for the TV. Polls api/feed.php; no input needed.
require __DIR__ . '/src/bootstrap.php';

$pageTitle = 'Photo display';
$bodyClass = 'theme-display';
require __DIR__ . '/partials/head.php';
?>
<main id="main" class="display-root" aria-label="Photo slideshow">
  <div id="stage" class="stage" hidden>
    <img class="slide" alt="">
    <img class="slide" alt="">
    <div class="progress" aria-hidden="true"><span id="progress-bar"></span></div>
  </div>

  <div id="connecting" class="display-message" hidden>
    <div class="spinner-block" role="status"><span class="spinner" aria-hidden="true"></span><span>Connecting…</span></div>
  </div>

  <div id="idle" class="display-message" hidden>
    <h1>Waiting for the next visitor</h1>
    <p>Add your photos at <strong id="kiosk-url"></strong></p>
  </div>

  <div id="display-error" class="display-message" role="alert" hidden>
    <h1>Can't reach the server</h1>
    <p>Retrying automatically…</p>
    <button type="button" class="btn btn--secondary" id="retry-now">Try now</button>
  </div>

  <div id="status-chip" class="status-chip" role="status" hidden>Reconnecting…</div>
</main>
<?php
$script = 'display.js';
require __DIR__ . '/partials/scripts.php';
