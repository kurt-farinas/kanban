<?php
// Optional config.local.php (git-ignored) returns an array overriding any of: host, user, pass, db, timezone.
// It may also define('BACKUP_COPY_DIR', '<folder>') before returning, to send the second backup copy somewhere other than OneDrive.
function db_config(): array
{
    static $c = null;
    if ($c === null) {
        $c = ['host' => '127.0.0.1', 'user' => 'root', 'pass' => '', 'db' => 'kanban', 'timezone' => null];
        if (is_file(__DIR__ . '/config.local.php')) {
            $c = array_merge($c, require __DIR__ . '/config.local.php');
        }
    }
    return $c;
}

// PHP's clock should match the PC and the database (XAMPP's php.ini default is Europe/Berlin).
if (db_config()['timezone']) {
    date_default_timezone_set(db_config()['timezone']);
}

function db(?string $name = null): PDO
{
    $c = db_config();
    $name ??= $c['db'];
    // An empty name connects to the server only (tests use it to create/drop kanban_test).
    $dsn = "mysql:host={$c['host']};charset=utf8mb4" . ($name === '' ? '' : ";dbname=$name");
    return new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 2, // seconds to connect; the Claude hooks must never hang
        // XAMPP's default sql_mode silently truncates bad data; fail loudly instead.
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET sql_mode = 'STRICT_ALL_TABLES'",
    ]);
}

// Dollars per million tokens for the Sessions page's cost estimate: [input, output, cache write 5 min, cache write 1 h, cache read].
// From the claude-api skill's model docs (cached 2026-11-03). Haiku's cache prices are the standard ratios (x1.25, x2, x0.1).
const PRICES = [
    'claude-opus-5-5' => [4, 20, 5, 8, 0.20],
    'claude-fable-5-2' => [8, 40, 10, 16, 0.20],
    'claude-sonnet-5-5' => [2, 10, 2.50, 4, 0.10],
    'claude-haiku-5-5' => [0.10, 0.50, 0.125, 0.20, 0.01],
];
