<?php
// GET ?f=<uuid>.<ext> -> the image. Opaque names only; no directory listing, no path tricks.
require __DIR__ . '/../src/bootstrap.php';

$name = $_GET['f'] ?? '';
$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

if (!is_string($name) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(jpg|png|webp)\z/', $name, $m)
    || !is_file($path = UPLOAD_DIR . '/' . $name)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

$etag = '"' . md5($name . filemtime($path) . filesize($path)) . '"';
header('ETag: ' . $etag);
header('Cache-Control: private, no-cache');   // always revalidate, so deleted photos disappear
header('X-Content-Type-Options: nosniff');
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Type: ' . $types[$m[1]]);
header('Content-Length: ' . filesize($path));
readfile($path);
