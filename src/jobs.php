<?php
// Slideshow FIFO queue. One job per upload; the display plays the oldest pending job.
declare(strict_types=1);

function create_job(PDO $db, array $photoIds): string
{
    $id = uuid_v4();
    $db->prepare('INSERT INTO jobs (id, photo_ids, created_at) VALUES (?, ?, ?)')
        ->execute([$id, json_encode(array_values($photoIds)), now_sql()]);
    return $id;
}

/** Photos in the given order, skipping any that were deleted since the job was queued. */
function resolve_slides(PDO $db, array $ids): array
{
    if (!$ids) {
        return [];
    }
    $st = $db->prepare('SELECT id, filename FROM photos WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $byId = [];
    foreach ($st->fetchAll() as $row) {
        $byId[(int) $row['id']] = ['id' => (int) $row['id'], 'url' => photo_url($row['filename'])];
    }
    $slides = [];
    foreach ($ids as $id) {
        if (isset($byId[(int) $id])) {
            $slides[] = $byId[(int) $id];
        }
    }
    return $slides;
}

/** The job to play now, or null. Drops stale jobs and jobs whose photos are all gone. */
function current_job(): ?array
{
    $db = db();
    $db->prepare('UPDATE jobs SET completed_at = ? WHERE completed_at IS NULL AND created_at < ?')
        ->execute([now_sql(), now_sql(time() - (int) config('queue_stale_minutes') * 60)]);

    while ($row = $db->query('SELECT id, photo_ids FROM jobs WHERE completed_at IS NULL ORDER BY seq ASC LIMIT 1')->fetch()) {
        $slides = resolve_slides($db, json_decode($row['photo_ids'], true) ?: []);
        if ($slides) {
            return ['jobId' => $row['id'], 'slideMs' => (int) config('slide_duration_ms'), 'slides' => $slides];
        }
        complete_job($row['id']);
    }
    return null;
}

/** Idempotent: completing an already-completed or unknown job is a no-op. */
function complete_job(string $jobId): void
{
    db()->prepare('UPDATE jobs SET completed_at = ? WHERE id = ? AND completed_at IS NULL')->execute([now_sql(), $jobId]);
}
