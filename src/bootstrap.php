<?php
// Shared setup: config, error type, JSON helpers. Every entry point requires this first.
declare(strict_types=1);

date_default_timezone_set('UTC');
define('ROOT', dirname(__DIR__));
define('UPLOAD_DIR', ROOT . '/uploads');

foreach (['db', 'validation', 'rate_limit', 'auth', 'visitors', 'jobs', 'photos'] as $module) {
    require_once __DIR__ . "/$module.php";
}

function config(?string $key = null): mixed
{
    static $cfg = null;
    $cfg ??= require is_file(ROOT . '/config.php') ? ROOT . '/config.php' : ROOT . '/config.sample.php';
    return $key === null ? $cfg : $cfg[$key];
}

/** Values the browser needs (limits mirror the server's; the server stays authoritative). */
function app_public_config(): array
{
    return [
        'maxFileMb'      => (int) config('max_file_mb'),
        'maxFiles'       => (int) config('max_files'),
        'allowedTypes'   => array_keys(ALLOWED_TYPES),
        'pollIntervalMs' => (int) config('poll_interval_ms'),
    ];
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now_sql(?int $ts = null): string
{
    $d = $ts === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : new DateTimeImmutable('@' . $ts);
    return $d->format('Y-m-d H:i:s.v');
}

function uuid_v4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/* ---------- API plumbing ---------- */

final class ApiException extends RuntimeException
{
    public function __construct(
        public int $status,
        public string $errorCode,
        string $message,
        public array $fields = [],
        public ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}

function fail(int $status, string $code, string $message, array $fields = [], ?int $retryAfter = null): never
{
    throw new ApiException($status, $code, $message, $fields, $retryAfter);
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    if ($status !== 204) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

/** Runs an endpoint and turns exceptions into the JSON error shape {code, message, fields?}. */
function api(callable $handler): void
{
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('Referrer-Policy: same-origin');
    try {
        $handler();
    } catch (ApiException $e) {
        if ($e->retryAfter !== null) {
            header('Retry-After: ' . $e->retryAfter);
        }
        $body = ['code' => $e->errorCode, 'message' => $e->getMessage()];
        if ($e->fields) {
            $body['fields'] = $e->fields;
        }
        json_out($body, $e->status);
    } catch (Throwable $e) {
        error_log((string) $e);
        json_out(['code' => 'INTERNAL', 'message' => config('debug') ? $e->getMessage() : 'Something went wrong.'], 500);
    }
}

function require_method(string ...$allowed): string
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        fail(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.');
    }
    return $method;
}

/** CSRF guard: browsers cannot add this header to cross-site form posts. */
function require_xhr(): void
{
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') {
        fail(403, 'BAD_REQUEST', 'Invalid request.');
    }
}

function read_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail(400, 'BAD_JSON', 'Invalid request body.');
    }
    return $data;
}
