<?php
// GET -> {job: {jobId, slideMs, slides[{id,url}]} | null}  (the slideshow job to play now)
require __DIR__ . '/../src/bootstrap.php';

api(function () {
    require_method('GET');
    json_out(['job' => current_job()]);
});
