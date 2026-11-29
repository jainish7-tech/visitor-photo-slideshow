<?php
// Visitor self-service (name + last 4 required).
//   POST   {name, last4}                 -> {photos[]}   (404 if nothing matches)
//   DELETE {name, last4, photoIds[]}     -> {photos[]}   (remaining photos)
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    $method = require_method('POST', 'DELETE');
    require_xhr();

    rate_limit_check('lookup', 20, 900);
    rate_limit_hit('lookup');

    $in = read_json();
    [$visitor, $errors] = validate_visitor($in, true);
    $ids = $method === 'DELETE' ? validate_photo_ids($in['photoIds'] ?? null, $errors) : [];
    if ($errors) {
        fail(400, 'VALIDATION', 'Please fix the highlighted fields.', $errors);
    }

    if ($method === 'POST') {
        $photos = find_my_photos($visitor['name'], $visitor['last4']);
        if (!$photos) {
            fail(404, 'NOT_FOUND', NOT_FOUND_MESSAGE); // same answer for wrong name or wrong digits
        }
        json_out(['photos' => $photos]);
    }

    json_out(['photos' => delete_my_photos($visitor['name'], $visitor['last4'], $ids)]);
});
