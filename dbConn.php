<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

// PlanGenius runs on Malaysian time everywhere ("today", due dates, study session dates).
// Without this, Render uses UTC, so before 8 AM in Malaysia "today" was still yesterday.
// Notification timestamps are saved in UTC explicitly, so they are not affected.
date_default_timezone_set('Asia/Kuala_Lumpur');

$envDirectory = is_file(__DIR__ . '/.env') ? __DIR__ : __DIR__ . '/.env';
$envFiles = is_file($envDirectory . '/.env') ? ['.env'] : ['.env.local'];
Dotenv\Dotenv::createImmutable($envDirectory, $envFiles)->safeLoad();

$requiredDatabaseVariables = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
foreach ($requiredDatabaseVariables as $variable) {
  if (!isset($_ENV[$variable]) || $_ENV[$variable] === '') {
    die('Database configuration is incomplete. Set ' . $variable . ' in .env.');
  }
}

$host = $_ENV['DB_HOST'];
$port = $_ENV['DB_PORT'];
$dbname = $_ENV['DB_NAME'];
$user = $_ENV['DB_USER'];
$password = $_ENV['DB_PASSWORD'];

try {
  if (function_exists('plangenius_db')) {
    // On Render: reuse the connection already opened for the login session store (includes/session_bootstrap.php)
    $conn = plangenius_db();
  } else {
    $conn = new PDO("pgsql:host=$host;port=$port;dbname=$dbname;sslmode=require", $user, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  }
} catch (PDOException $e) {
  error_log("PlanGenius DB connection failed: " . $e->getMessage());
  http_response_code(503);
  die("The service is temporarily unavailable. Please try again in a moment.");
}
?>