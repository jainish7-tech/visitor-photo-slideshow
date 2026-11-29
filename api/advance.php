<?php
// POST {jobId} -> 204. Marks the job complete so the next one plays. Idempotent.
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    require_method('POST');
    require_xhr();
    $jobId = read_json()['jobId'] ?? null;
    if (!is_string($jobId) || !preg_match('/^[0-9a-f-]{36}\z/', $jobId)) {
        fail(400, 'VALIDATION', 'Invalid job.', ['jobId' => 'Invalid job.']);
    }
    complete_job($jobId);
    json_out(null, 204);
});
