<?php
// POST multipart: name, last4?, consent, files[]  ->  201 {visitorName, returning, photos[]}
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    require_method('POST');
    require_xhr();

    // Body larger than post_max_size arrives empty: report it instead of a misleading consent error.
    if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        fail(413, 'FILE_TOO_LARGE', 'That upload is too large. Choose fewer or smaller photos.');
    }

    // Consent is mandatory and enforced here, before anything is validated or stored.
    if (($_POST['consent'] ?? '') !== 'true') {
        fail(403, 'CONSENT_REQUIRED', 'You must agree before uploading.');
    }

    [$visitor, $errors] = validate_visitor($_POST);
    $files = uploaded_files();
    if (!$files) {
        $errors['files'] = 'Choose at least one photo.';
    } elseif (count($files) > (int) config('max_files')) {
        $errors['files'] = 'You can add up to ' . config('max_files') . ' photos at a time.';
    }
    if ($errors) {
        fail(400, 'VALIDATION', 'Please fix the highlighted fields.', $errors);
    }

    $result = save_upload($visitor['name'], $visitor['last4'], $files);
    maybe_purge();
    json_out($result, 201);
});
