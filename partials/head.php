<?php /** Opens the page. Expects $pageTitle and optional $bodyClass. */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="<?= e($bodyClass ?? 'theme-light') ?>">
<a class="skip-link" href="#main">Skip to content</a>
<div id="live" class="sr-only" aria-live="polite"></div>
