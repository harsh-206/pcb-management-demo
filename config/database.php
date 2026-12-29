<?php
declare(strict_types=1);

/**
 * Load optional local .env file (never committed to Git or Docker images).
 * Existing environment variables always take precedence.
 */
$envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
if (is_file($envFile) && is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $trimmed, 2);
        $key = trim($key);
        $val = trim($val, " \t\n\r\0\x0B\"'");
        if ($key !== '' && getenv($key) === false) {
            putenv("$key=$val");
            $_ENV[$key] = $val;
        }
    }
}

$databaseUrl = getenv('DATABASE_URL');
if (is_string($databaseUrl) && $databaseUrl !== '') {
    $parts = parse_url($databaseUrl);
    if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
        error_log('[Database Config] Invalid DATABASE_URL format.');
        http_response_code(500);
        die('Database configuration error.');
    }
    $host = (string) $parts['host'];
    $port = (string) ($parts['port'] ?? '5432');
    $dbname = ltrim((string) $parts['path'], '/');
    $username = isset($parts['user']) ? urldecode((string) $parts['user']) : '';
    $password = isset($parts['pass']) ? urldecode((string) $parts['pass']) : '';
    $queryParams = [];
    if (!empty($parts['query'])) {
        parse_str((string) $parts['query'], $queryParams);
    }
    $sslmode = (string) ($queryParams['sslmode'] ?? (getenv('DB_SSLMODE') ?: 'prefer'));
} else {
    $host = (string) (getenv('DB_HOST') ?: '');
    $port = (string) (getenv('DB_PORT') ?: '5432');
    $dbname = (string) (getenv('DB_NAME') ?: '');
    $username = (string) (getenv('DB_USER') ?: '');
    $password = (string) (getenv('DB_PASSWORD') ?: '');
    $sslmode = (string) (getenv('DB_SSLMODE') ?: 'prefer');
}

if ($host === '' || $dbname === '' || $username === '') {
    error_log('[Database Config] Missing required PostgreSQL environment variables (DATABASE_URL or DB_HOST/DB_NAME/DB_USER/DB_PASSWORD).');
    http_response_code(500);
    die('Database connection failed.');
}

try {
    $dsn = "pgsql:host=$host;port=$port;dbname=$dbname";
    if ($sslmode !== '') {
        $dsn .= ";sslmode=$sslmode";
    }
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (PDOException $e) {
    error_log('[Database Config] PostgreSQL connection failed: ' . $e->getMessage());
    http_response_code(500);
    die('Database connection failed.');
}
