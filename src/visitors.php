<?php
// Visitor identity: normalized name + optional last-4 digits. NULL last4 never matches.
declare(strict_types=1);

function find_visitor(PDO $db, string $name, ?string $last4, bool $lock = false): ?array
{
    if ($last4 === null) {
        return null;
    }
    $st = $db->prepare('SELECT id FROM visitors WHERE name_norm = ? AND ident_last4 = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([normalize_name($name), $last4]);
    return $st->fetch() ?: null;
}

/** @return array{0: string, 1: bool} [visitorId, returning]. Call inside a transaction. */
function find_or_create_visitor(PDO $db, string $name, ?string $last4): array
{
    $now = now_sql();
    if ($existing = find_visitor($db, $name, $last4)) {
        $db->prepare('UPDATE visitors SET last_seen_at = ? WHERE id = ?')->execute([$now, $existing['id']]);
        return [$existing['id'], true];
    }

    $id = uuid_v4();
    try {
        // Consent has been verified by the caller; consent_at records the first consent.
        $db->prepare('INSERT INTO visitors (id, name_display, name_norm, ident_last4, consent, consent_at, created_at, last_seen_at)
                      VALUES (?, ?, ?, ?, 1, ?, ?, ?)')
            ->execute([$id, $name, normalize_name($name), $last4, $now, $now, $now]);
        return [$id, false];
    } catch (PDOException $e) {
        // Lost a race with a simultaneous first upload for the same identity: use that row.
        if ((int) ($e->errorInfo[1] ?? 0) === 1062 && ($again = find_visitor($db, $name, $last4, true))) {
            return [$again['id'], true];
        }
        throw $e;
    }
}

function delete_visitor_if_empty(PDO $db, string $visitorId): void
{
    $db->prepare('DELETE FROM visitors WHERE id = ? AND NOT EXISTS (SELECT 1 FROM photos WHERE visitor_id = ?)')
        ->execute([$visitorId, $visitorId]);
}
