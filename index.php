<?php
// Kiosk page: visitors upload photos, or look up / delete their own.
require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/partials/fields.php';

$pageTitle = 'Share your photos';
$bodyClass = 'theme-light';
require __DIR__ . '/partials/head.php';
?>
<div class="app-shell">

  <!-- ===== NAVIGATION BAR ===== -->
  <nav class="app-nav" aria-label="Main navigation">
    <a href="index.php" class="app-nav__brand">
      <span class="app-nav__logo">📸</span>
      <span>Photo Kiosk</span>
    </a>
    <ul class="app-nav__links">
      <li><a href="index.php" class="app-nav__link app-nav__link--active">Upload</a></li>
      <li><a href="display.php" class="app-nav__link" target="_blank" rel="noopener">Slideshow</a></li>
      <li><a href="admin.php" class="app-nav__link">Operator</a></li>
    </ul>
    <button type="button" class="app-nav__toggle" id="nav-toggle" aria-label="Toggle menu" aria-expanded="false">
      <span></span><span></span><span></span>
    </button>
  </nav>

  <header class="app-header"><h1 id="page-title">Share your photos</h1></header>

  <main id="main" class="container">

    <!-- ===== Upload mode ===== -->
    <section id="upload-view">
      <form id="upload-form" class="card stack" novalidate>
        <div id="form-summary" class="error-box" role="alert" hidden>Please fix the highlighted fields.</div>

        <div class="form-cols">
          <fieldset class="fieldset">
            <legend>Who are you?</legend>
            <?php
            text_field('name', 'Name', ['required' => true, 'attrs' => 'maxlength="60" autocomplete="off"']);
            text_field('last4', 'Last 4 digits of your phone', [
                'hint'  => 'Optional. Add them to see your earlier photos next time. Without them you are treated as a new visitor every time.',
                'attrs' => 'inputmode="numeric" maxlength="4" autocomplete="off"',
            ]);
            ?>
          </fieldset>

          <fieldset class="fieldset">
            <legend>Your photos</legend>
            <input type="file" id="photo-input" accept="image/jpeg,image/png,image/webp" multiple hidden>
            <button type="button" class="btn btn--secondary" id="choose-photos" aria-describedby="choose-photos-error">Choose or take photos</button>
            <p class="field__error" id="choose-photos-error" hidden></p>
            <ul id="photo-problems" class="problems" role="alert" hidden></ul>
            <ul id="thumbs" class="thumbs" aria-label="Selected photos"></ul>
            <div id="thumbs-empty" class="empty empty--compact"><p class="empty__title">No photos selected yet</p></div>
          </fieldset>
        </div>

        <div class="field">
          <label class="check" for="consent">
            <input type="checkbox" id="consent" aria-describedby="consent-error">
            <span>I agree that my photos will be shown on the display screen and stored on this system. I can ask to have them deleted at any time. <span class="field__req">(required)</span></span>
          </label>
          <p class="field__error" id="consent-error" hidden></p>
        </div>

        <div id="send-error"></div>
        <button type="submit" class="btn btn--primary" id="send-btn">Send to the screen</button>
      </form>

      <!-- ===== SUCCESS VIEW with latest slideshow preview ===== -->
      <section id="success-view" class="card stack" aria-labelledby="success-title" hidden>
        <h2 id="success-title" tabindex="-1"></h2>
        <p id="success-text"></p>
        <p id="success-hint" class="hint-box">Add your last 4 digits next time to see your earlier photos together.</p>
        <div id="success-grid"></div>

        <!-- NEW: Button to open the live slideshow -->
        <div class="row row--actions">
          <button type="button" class="btn btn--secondary" id="add-more">Add more photos</button>
          <a href="display.php" target="_blank" rel="noopener" class="btn btn--primary" id="view-slideshow-btn">
            ▶ View Slideshow
          </a>
          <button type="button" class="btn btn--ghost" id="done-btn">Done</button>
        </div>

        <!-- NEW: Latest slideshow inline preview -->
        <div class="latest-slideshow" id="latest-slideshow">
          <div class="latest-slideshow__header">
            <h3>Latest slides on screen</h3>
            <span class="latest-slideshow__live">● LIVE</span>
          </div>
          <div class="latest-slideshow__stage" id="latest-stage">
            <p class="latest-slideshow__empty">Your photos are queued — they will play on the TV shortly.</p>
          </div>
        </div>
      </section>
    </section>

    <!-- ===== My photos mode ===== -->
    <section id="manage-view" hidden>
      <form id="manage-form" class="card stack" novalidate>
        <fieldset class="fieldset">
          <legend>Find your photos</legend>
          <?php
          text_field('m-name', 'Name', ['required' => true, 'attrs' => 'maxlength="60" autocomplete="off"']);
          text_field('m-last4', 'Last 4 digits of your phone', [
              'required' => true,
              'hint'     => 'Use the same digits you entered when you uploaded.',
              'attrs'    => 'inputmode="numeric" maxlength="4" autocomplete="off"',
          ]);
          ?>
        </fieldset>
        <button type="submit" class="btn btn--primary">Find my photos</button>
      </form>

      <div id="m-loading" class="card" hidden>
        <div class="spinner-block" role="status"><span class="spinner" aria-hidden="true"></span><span>Looking for your photos…</span></div>
      </div>
      <div id="m-error" class="card" hidden></div>
      <div id="m-empty" class="card empty" hidden>
        <h2 class="empty__title" id="m-empty-title"></h2>
        <p id="m-empty-text"></p>
        <div class="row">
          <button type="button" class="btn btn--secondary" id="m-try-again">Try again</button>
          <button type="button" class="btn btn--ghost" id="m-empty-done">Done</button>
        </div>
      </div>
      <section id="m-results" class="card stack" aria-labelledby="m-results-title" hidden>
        <h2 id="m-results-title">Your photos</h2>
        <p id="m-notice" role="status"></p>
        <p id="m-hint">Select the photos you want to delete.</p>
        <div id="m-grid"></div>
        <div class="row">
          <button type="button" class="btn btn--secondary" id="m-select-all">Select all</button>
          <button type="button" class="btn btn--danger" id="m-delete" aria-describedby="m-hint" disabled>Delete selected (0)</button>
          <button type="button" class="btn btn--ghost" id="m-done">Done</button>
        </div>
      </section>
    </section>

  </main>

  <footer class="app-footer">
    <p>Photos are shown on the display screen and stored on this system.</p>
    <button type="button" class="link" id="mode-toggle">My photos / delete</button>
  </footer>
</div>
<?php
$script = 'kiosk.js';
require __DIR__ . '/partials/scripts.php';