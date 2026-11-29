<?php
// Per-IP attempt counters stored in MySQL (PHP has no shared memory between requests).
declare(strict_types=1);

function client_ip(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

/** Throws 429 (with Retry-After) when this IP already used up $limit hits in the window. */
function rate_limit_check(string $bucket, int $limit, int $windowSec): void
{
    $db = db();
    $db->prepare('DELETE FROM rate_limits WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 3600)]);

    $st = $db->prepare('SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM rate_limits WHERE bucket = ? AND ip = ? AND created_at >= ?');
    $st->execute([$bucket, client_ip(), gmdate('Y-m-d H:i:s', time() - $windowSec)]);
    $row = $st->fetch();

    if ((int) $row['n'] >= $limit) {
        $retry = max(1, $windowSec - (time() - (int) strtotime($row['oldest'] . ' UTC')));
        fail(429, 'RATE_LIMITED', 'Too many attempts. Please wait and try again.', [], $retry);
    }
}

function rate_limit_hit(string $bucket): void
{
    db()->prepare('INSERT INTO rate_limits (bucket, ip, created_at) VALUES (?, ?, ?)')
        ->execute([$bucket, client_ip(), gmdate('Y-m-d H:i:s')]);
}
