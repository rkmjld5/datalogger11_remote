<?php
/*
 * DATALOGGER9_REMOTE - Render / TiDB Cloud configuration
 * Adapted from the user's working XAMPP config.php.
 * Set these as Render Environment Variables; do not upload a .env file:
 * DB_HOST, DB_USER, DB_PASSWORD, DB_NAME=espdemo2, DB_PORT=4000,
 * ESP_API_TOKEN, and optionally DB_SSL_CA.
 */

date_default_timezone_set('UTC');

if (!function_exists('dataLoggerEnv')) {
    function dataLoggerEnv(string $key, string $default = ''): string {
        $value = getenv($key);
        return $value === false ? $default : trim((string)$value);
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$servername = dataLoggerEnv('DB_HOST');
$dbUsername = dataLoggerEnv('DB_USER');
$dbPassword = dataLoggerEnv('DB_PASSWORD');
$dbname = dataLoggerEnv('DB_NAME', 'espdemo2');
$dbport = (int)dataLoggerEnv('DB_PORT', '4000');
$sslCa = dataLoggerEnv('DB_SSL_CA', '/etc/ssl/certs/ca-certificates.crt');

if ($servername === '' || $dbUsername === '' || $dbPassword === '' ||
    $dbname === '' || $dbport < 1 || $dbport > 65535) {
    error_log('DATALOGGER9_REMOTE: Missing or invalid TiDB connection environment variables.');
    http_response_code(500);
    exit('Database configuration error. Check Render environment variables.');
}

try {
    $conn = mysqli_init();
    if (!$conn) {
        throw new RuntimeException('Unable to initialize MySQL connection.');
    }
    $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 15);

    if ($sslCa !== '' && is_readable($sslCa)) {
        $conn->ssl_set(null, null, $sslCa, null, null);
    } else {
        // Render's system CA bundle is normally available at the default path.
        // Do not silently continue without TLS to TiDB Cloud.
        throw new RuntimeException('TiDB TLS CA file is missing or unreadable: ' . $sslCa);
    }

    $conn->real_connect(
        $servername,
        $dbUsername,
        $dbPassword,
        $dbname,
        $dbport,
        null,
        MYSQLI_CLIENT_SSL
    );
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+00:00'");

} catch (Throwable $e) {
    error_log('DATALOGGER9_REMOTE database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('TiDB Cloud connection failed. Check Render database environment variables and TLS CA settings.');
}

$ESP_API_TOKEN = dataLoggerEnv('ESP_API_TOKEN');
$API_TOKEN = dataLoggerEnv('API_TOKEN');

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}
