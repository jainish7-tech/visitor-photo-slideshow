<?php
// PDO connection. Creates the database and tables on first use (zero-setup on XAMPP).
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $c = config('db');
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    $dsn = fn (?string $name) => "mysql:host={$c['host']};port={$c['port']};" . ($name ? "dbname=$name;" : '') . 'charset=utf8mb4';

    try {
        $pdo = new PDO($dsn($c['name']), $c['user'], $c['password'], $options);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? $e->getCode()) !== 1049) { // 1049 = unknown database
            throw $e;
        }
        $admin = new PDO($dsn(null), $c['user'], $c['password'], $options);
        $admin->exec("CREATE DATABASE IF NOT EXISTS `{$c['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO($dsn($c['name']), $c['user'], $c['password'], $options);
    }

    ensure_schema($pdo);
    return $pdo;
}

function ensure_schema(PDO $pdo): void
{
    try {
        $pdo->query('SELECT 1 FROM rate_limits LIMIT 0')->closeCursor(); // last table in schema.sql
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') { // base table not found
            throw $e;
        }
        $pdo->exec((string) file_get_contents(ROOT . '/sql/schema.sql'));
    }
}
