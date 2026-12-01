<?php
declare(strict_types=1);

/**
 * Loaded automatically before every PHP page on Render (auto_prepend_file in the Dockerfile).
 * Makes session_start() keep logins in the database instead of on Render's temporary disk.
 *
 * On XAMPP/localhost this file is not loaded, so logins keep using normal session files.
 */

require_once __DIR__ . '/DbSessionHandler.php';

/**
 * One shared database connection per request, used by the session store and by dbConn.php,
 * so each page opens only one connection to Supabase.
 */
function plangenius_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $env = static function (string $name): string {
        $value = $_ENV[$name] ?? getenv($name);
        return is_string($value) ? trim($value) : '';
    };

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s;sslmode=require',
        $env('DB_HOST'),
        $env('DB_PORT'),
        $env('DB_NAME')
    );
    $pdo = new PDO($dsn, $env('DB_USER'), $env('DB_PASSWORD'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

// Only take over sessions when the database settings exist (and not for command-line scripts)
if (PHP_SAPI !== 'cli' && (($_ENV['DB_HOST'] ?? getenv('DB_HOST')) ?: '') !== '') {
    session_set_save_handler(new DbSessionHandler('plangenius_db'), true);
}
