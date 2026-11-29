<?php
// POST {pin} -> 204 + session cookie. Failed attempts are rate-limited (5 per 15 minutes per IP).
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    require_method('POST');
    require_xhr();
    rate_limit_check('login', 5, 900);

    $pin = read_json()['pin'] ?? null;
    if (!is_string($pin) || $pin === '' || strlen($pin) > 128) {
        fail(400, 'VALIDATION', 'Enter the operator PIN.', ['pin' => 'Enter the operator PIN.']);
    }
    if (!password_verify($pin, (string) config('operator_pin_hash'))) {
        rate_limit_hit('login');
        fail(401, 'BAD_PIN', 'Incorrect PIN.');
    }
    operator_login();
    json_out(null, 204);
});
