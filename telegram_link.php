<?php
declare(strict_types=1);

/**
 * JSON endpoint for the "Telegram Alerts" card on notifications.php.
 * POST {"action": "status" | "start" | "check" | "test" | "toggle" | "disconnect", "enabled": bool}
 */
require_once __DIR__ . '/dbConn.php';
require_once __DIR__ . '/includes/TelegramService.php';

session_start();
header('Content-Type: application/json');

$studentID = (int)($_SESSION['studentID'] ?? 0);
if ($studentID <= 0) {
    http_response_code(401);
    exit(json_encode(['success' => false, 'error' => 'Please log in again.']));
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['success' => false, 'error' => 'POST required.']));
}

$input = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = (string)($input['action'] ?? 'status');
$telegram = new TelegramService($conn);

if (!$telegram->isConfigured()) {
    exit(json_encode(['success' => false, 'configured' => false, 'error' => 'Telegram alerts are not set up on this server yet.']));
}

$status = static function () use ($telegram, $studentID): array {
    $link = $telegram->linkFor($studentID);
    return [
        'success' => true,
        'configured' => true,
        'linked' => (bool)($link['linked'] ?? false),
        'enabled' => (bool)($link['enabled'] ?? true),
        'username' => $link['username'] ?? null,
        'bot' => $telegram->botUsername(),
    ];
};

try {
    switch ($action) {
        case 'start':
            // One-time link the student opens in Telegram
            echo json_encode($status() + ['link' => $telegram->startLink($studentID)]);
            break;

        case 'check':
            // Called every few seconds while the student presses "Start" in Telegram
            $telegram->processUpdates();
            echo json_encode($status());
            break;

        case 'test':
            $chatId = $telegram->chatIdFor($studentID);
            if ($chatId === null) {
                echo json_encode(['success' => false, 'error' => 'Telegram is not connected or is turned off.']);
                break;
            }
            $name = trim((string)($_SESSION['firstName'] ?? ''));
            $ok = $telegram->sendMessage(
                $chatId,
                "🔔 <b>PlanGenius test message</b>\n\nHi" . ($name !== '' ? ' ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') : '') .
                "! Telegram reminders are working. You'll get assignment, exam and study reminders here."
            );
            echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => 'Could not send the test message. Try reconnecting Telegram.']);
            break;

        case 'toggle':
            $telegram->setEnabled($studentID, !empty($input['enabled']));
            echo json_encode($status());
            break;

        case 'disconnect':
            $telegram->unlink($studentID);
            echo json_encode($status());
            break;

        default:
            echo json_encode($status());
    }
} catch (Throwable $e) {
    error_log('PlanGenius telegram_link error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Please try again.']);
}
