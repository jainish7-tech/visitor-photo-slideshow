<?php
// Operator only.  GET -> {photos[]}   DELETE ?id=12 -> 204 (removes the row and the file)
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    $method = require_method('GET', 'DELETE');
    require_operator();

    if ($method === 'GET') {
        json_out(['photos' => admin_list_photos()]);
    }

    require_xhr();
    $id = $_GET['id'] ?? '';
    if (!is_string($id) || !ctype_digit($id) || (int) $id < 1) {
        fail(400, 'VALIDATION', 'Invalid photo id.');
    }
    admin_delete_photo((int) $id);
    json_out(null, 204);
});
