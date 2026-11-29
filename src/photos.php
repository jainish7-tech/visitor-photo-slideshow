<?php
// Photo storage and queries. Files live in uploads/ under opaque UUID names; the DB holds metadata.
declare(strict_types=1);

const ALLOWED_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

function photo_url(string $filename): string
{
    return 'api/file.php?f=' . rawurlencode($filename);
}

function unlink_files(array $filenames): void
{
    foreach ($filenames as $name) {
        $path = UPLOAD_DIR . '/' . basename($name);
        if (is_file($path) && !@unlink($path)) {
            error_log("Could not delete $path");
        }
    }
}

/** Validates real file types, stores files, saves metadata and queues one slideshow job. */
function save_upload(string $name, ?string $last4, array $files): array
{
    $limit = (int) config('max_file_mb') * 1024 * 1024;
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $prepared = [];

    foreach ($files as $f) {
        if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > $limit) {
            fail(413, 'FILE_TOO_LARGE', 'A photo is too large (max ' . config('max_file_mb') . ' MB).');
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp'])) {
            fail(400, 'UPLOAD_FAILED', 'A photo could not be received. Please try again.');
        }
        $mime = $finfo->file($f['tmp']) ?: '';
        if (!isset(ALLOWED_TYPES[$mime]) || @getimagesize($f['tmp']) === false) {
            fail(415, 'UNSUPPORTED_TYPE', 'Only JPEG, PNG or WebP images are allowed.');
        }
        $prepared[] = ['tmp' => $f['tmp'], 'mime' => $mime, 'bytes' => $f['size'], 'filename' => uuid_v4() . '.' . ALLOWED_TYPES[$mime]];
    }

    $db = db();
    $written = [];
    try {
        foreach ($prepared as $p) {
            if (!move_uploaded_file($p['tmp'], UPLOAD_DIR . '/' . $p['filename'])) {
                throw new RuntimeException('Could not store an uploaded file.');
            }
            $written[] = $p['filename'];
        }

        $db->beginTransaction();
        [$visitorId, $returning] = find_or_create_visitor($db, $name, $last4);

        $now = now_sql();
        $insert = $db->prepare('INSERT INTO photos (visitor_id, filename, mime, bytes, uploaded_at) VALUES (?, ?, ?, ?, ?)');
        $newIds = [];
        foreach ($prepared as $p) {
            $insert->execute([$visitorId, $p['filename'], $p['mime'], $p['bytes'], $now]);
            $newIds[] = (int) $db->lastInsertId();
        }

        $prior = prior_photo_ids($db, $visitorId, $newIds);
        create_job($db, array_merge($newIds, $prior)); // new photos first, then prior oldest -> newest
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        unlink_files($written);
        throw $e;
    }

    $photos = array_map(
        fn (array $s) => $s + ['isNew' => in_array($s['id'], $newIds, true)],
        resolve_slides($db, array_merge($newIds, $prior)),
    );
    return ['visitorName' => $name, 'returning' => $returning, 'photos' => $photos];
}

/** Most recent earlier photos of a visitor (capped), returned oldest -> newest. */
function prior_photo_ids(PDO $db, string $visitorId, array $excludeIds): array
{
    $cap = max(0, (int) config('max_prior_slides'));
    if ($cap === 0) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($excludeIds), '?'));
    $st = $db->prepare("SELECT id FROM photos WHERE visitor_id = ? AND id NOT IN ($marks) ORDER BY uploaded_at DESC, id DESC LIMIT $cap");
    $st->execute([$visitorId, ...$excludeIds]);
    return array_reverse(array_map('intval', array_column($st->fetchAll(), 'id')));
}

function photos_of_visitor(PDO $db, string $visitorId): array
{
    $st = $db->prepare('SELECT id, filename FROM photos WHERE visitor_id = ? ORDER BY uploaded_at ASC, id ASC');
    $st->execute([$visitorId]);
    return array_map(fn ($r) => ['id' => (int) $r['id'], 'url' => photo_url($r['filename'])], $st->fetchAll());
}

/** Visitor self-service: needs name + last 4 (a visitor without last 4 can never be matched). */
function find_my_photos(string $name, ?string $last4): array
{
    $db = db();
    $visitor = find_visitor($db, $name, $last4);
    return $visitor ? photos_of_visitor($db, $visitor['id']) : [];
}

function delete_my_photos(string $name, ?string $last4, array $ids): array
{
    $db = db();
    $visitor = find_visitor($db, $name, $last4);
    if (!$visitor) {
        fail(404, 'NOT_FOUND', NOT_FOUND_MESSAGE);
    }

    $db->beginTransaction();
    try {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, filename FROM photos WHERE visitor_id = ? AND id IN ($marks) FOR UPDATE");
        $st->execute([$visitor['id'], ...$ids]);
        $rows = $st->fetchAll();
        if ($rows) {
            $del = implode(',', array_fill(0, count($rows), '?'));
            $db->prepare("DELETE FROM photos WHERE id IN ($del)")->execute(array_column($rows, 'id'));
        }
        delete_visitor_if_empty($db, $visitor['id']); // last photo gone -> remove name/digits too
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    unlink_files(array_column($rows, 'filename'));
    return photos_of_visitor($db, $visitor['id']);
}

function admin_list_photos(): array
{
    $rows = db()->query('SELECT p.id, p.filename, p.mime, p.bytes, p.uploaded_at, v.name_display
                         FROM photos p JOIN visitors v ON v.id = p.visitor_id
                         ORDER BY p.uploaded_at DESC, p.id DESC')->fetchAll();
    return array_map(fn ($r) => [
        'id'          => (int) $r['id'],
        'url'         => photo_url($r['filename']),
        'mime'        => $r['mime'],
        'bytes'       => (int) $r['bytes'],
        'uploadedAt'  => (new DateTimeImmutable($r['uploaded_at'] . ' UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        'visitorName' => $r['name_display'],
    ], $rows);
}

function admin_delete_photo(int $id): void
{
    $db = db();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT filename, visitor_id FROM photos WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $photo = $st->fetch();
        if (!$photo) {
            $db->rollBack();
            fail(404, 'NOT_FOUND', 'Photo not found.');
        }
        $db->prepare('DELETE FROM photos WHERE id = ?')->execute([$id]);
        delete_visitor_if_empty($db, $photo['visitor_id']);
        $db->commit();
    } catch (ApiException $e) {
        throw $e;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    unlink_files([$photo['filename']]);
}

/** Retention: delete old photos (rows + files), idle visitors without photos, and finished bookkeeping rows. */
function purge_expired(): void
{
    $days = (int) config('retention_days');
    if ($days <= 0) {
        return;
    }
    $db = db();
    $cutoff = now_sql(time() - $days * 86400);

    $st = $db->prepare('SELECT id, filename FROM photos WHERE uploaded_at < ?');
    $st->execute([$cutoff]);
    $rows = $st->fetchAll();
    if ($rows) {
        $marks = implode(',', array_fill(0, count($rows), '?'));
        $db->prepare("DELETE FROM photos WHERE id IN ($marks)")->execute(array_column($rows, 'id'));
        unlink_files(array_column($rows, 'filename'));
    }
    $db->prepare('DELETE v FROM visitors v LEFT JOIN photos p ON p.visitor_id = v.id WHERE p.id IS NULL AND v.last_seen_at < ?')->execute([$cutoff]);
    $db->prepare('DELETE FROM jobs WHERE completed_at IS NOT NULL AND completed_at < ?')->execute([now_sql(time() - 86400)]);
}

/** There is no cron on a typical XAMPP setup, so cleanup runs now and then on uploads. */
function maybe_purge(): void
{
    if (random_int(1, 20) === 1) {
        purge_expired();
    }
}
