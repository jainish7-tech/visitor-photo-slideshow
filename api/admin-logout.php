<?php
// POST -> 204. Destroys the operator session.
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    require_method('POST');
    require_xhr();
    operator_logout();
    json_out(null, 204);
});
