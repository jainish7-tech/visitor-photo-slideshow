<?php
// Operator area (PIN-gated by api/admin-*.php; this page only holds the shell).
require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/partials/fields.php';

$pageTitle = 'Operator area';
$bodyClass = 'theme-light';
require __DIR__ . '/partials/head.php';
?>
<div class="app-shell">
  <header class="app-header">
    <h1>Operator area</h1>
    <div class="row" id="toolbar" hidden>
      <button type="button" class="btn btn--secondary" id="refresh">Refresh</button>
      <button type="button" class="btn btn--ghost" id="logout">Log out</button>
    </div>
  </header>

  <main id="main" class="container">
    <div id="checking" class="card">
      <div class="spinner-block" role="status"><span class="spinner" aria-hidden="true"></span><span>Checking session…</span></div>
    </div>

    <div id="unreachable" class="card" hidden></div>

    <section id="signin" class="card narrow" hidden aria-labelledby="signin-title">
      <form id="signin-form" class="stack" novalidate>
        <h2 id="signin-title">Sign in</h2>
        <p id="signin-notice" class="hint-box" role="status" hidden></p>
        <?php text_field('pin', 'Operator PIN', ['required' => true, 'type' => 'password', 'attrs' => 'autocomplete="off" maxlength="128"']); ?>
        <p id="lock-message" class="field__error" role="alert" hidden>
          Too many attempts. Try again in <span id="countdown" aria-hidden="true"></span><span class="sr-only">a few minutes</span>.
        </p>
        <button type="submit" class="btn btn--primary" id="signin-btn">Sign in</button>
      </form>
    </section>

    <section id="panel" hidden aria-label="Uploaded photos">
      <p id="admin-notice" role="status"></p>
      <div id="list-slot"></div>
    </section>
  </main>

  <footer class="app-footer"><p id="count"></p></footer>
</div>
<?php
$script = 'admin.js';
require __DIR__ . '/partials/scripts.php';
