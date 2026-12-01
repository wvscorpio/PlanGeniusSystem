<?php
declare(strict_types=1);

/**
 * Sends PlanGenius reminders through a Telegram bot and links students' Telegram chats.
 *
 * Settings (Render > Environment, and .env/.env.local for localhost):
 *   TELEGRAM_BOT_TOKEN     from @BotFather (secret)
 *   TELEGRAM_BOT_USERNAME  the bot's username without "@", e.g. PlanGeniusRemindBot
 *
 * Linking works without a webhook: the student opens t.me/<bot>?start=<code>, presses Start,
 * and the site reads the bot's pending messages (getUpdates) to match the code to the student.
 * Links are stored in the telegram_links table (created automatically, Row Level Security on).
 */
final class TelegramService
{
    private const TABLE = 'telegram_links';

    private string $token;
    private string $botUsername;
    private string $lastError = '';
    private bool $tableReady = false;

    public function __construct(private PDO $conn)
    {
        $this->token = self::env('TELEGRAM_BOT_TOKEN');
        $this->botUsername = ltrim(self::env('TELEGRAM_BOT_USERNAME'), '@');
    }

    public function isConfigured(): bool
    {
        return $this->token !== '' && $this->botUsername !== '' && function_exists('curl_init');
    }

    public function botUsername(): string
    {
        return $this->botUsername;
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    // ---------------------------------------------------------------- messages

    /** Send an HTML-formatted message. Returns true on success (see lastError() otherwise). */
    public function sendMessage(int|string $chatId, string $html): bool
    {
        $result = $this->api('sendMessage', [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ]);
        return $result !== null;
    }

    /** Build the reminder text sent for assignments, exams and study sessions. */
    public static function reminderText(string $subject, array $details, string $timeLeft, ?string $link): string
    {
        $e = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $course = trim(($details['courseCode'] ?? '') . ' - ' . ($details['courseName'] ?? ''), ' -');

        $lines = ['<b>' . (stripos($subject, 'OVERDUE') !== false ? '⚠️' : '⏰') . ' ' . $e($subject) . '</b>', ''];
        if ($course !== '') $lines[] = '📚 ' . $e($course);
        if (!empty($details['title'])) $lines[] = '📝 ' . $e($details['title']);
        if (!empty($details['dueDate'])) {
            $time = (!empty($details['time']) && $details['time'] !== 'TBA') ? ' · ' . $details['time'] : '';
            $lines[] = '📅 ' . $e($details['dueDate'] . $time);
        }
        if (!empty($details['location']) && $details['location'] !== 'TBA') $lines[] = '📍 ' . $e($details['location']);
        if ($timeLeft !== '') $lines[] = '⏳ ' . $e($timeLeft);
        if ($link) $lines[] = "\n" . '<a href="' . $e($link) . '">Open in PlanGenius</a>';

        return implode("\n", $lines);
    }

    // ---------------------------------------------------------------- linking

    /** @return array{linked:bool, enabled:bool, username:?string}|null */
    public function linkFor(int $studentID): ?array
    {
        $row = $this->query(
            'SELECT chat_id, tg_username, enabled FROM ' . self::TABLE . ' WHERE student_id = :sid',
            [':sid' => $studentID]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }
        return [
            'linked' => $row['chat_id'] !== null,
            'enabled' => filter_var($row['enabled'], FILTER_VALIDATE_BOOLEAN),
            'username' => $row['tg_username'],
        ];
    }

    /** Chat ID to send reminders to, or null when not linked or turned off. */
    public function chatIdFor(int $studentID): ?string
    {
        $chat = $this->query(
            'SELECT chat_id FROM ' . self::TABLE . ' WHERE student_id = :sid AND chat_id IS NOT NULL AND enabled',
            [':sid' => $studentID]
        )->fetchColumn();
        return $chat === false || $chat === null ? null : (string)$chat;
    }

    /** Create a one-time code (valid 15 minutes) and return the t.me link that carries it. */
    public function startLink(int $studentID): string
    {
        $code = bin2hex(random_bytes(12));
        $this->query(
            'INSERT INTO ' . self::TABLE . ' (student_id, link_code, code_expires)
             VALUES (:sid, :code, NOW() + INTERVAL \'15 minutes\')
             ON CONFLICT (student_id) DO UPDATE SET link_code = EXCLUDED.link_code, code_expires = EXCLUDED.code_expires',
            [':sid' => $studentID, ':code' => $code]
        );
        return 'https://t.me/' . rawurlencode($this->botUsername) . '?start=' . $code;
    }

    public function unlink(int $studentID): void
    {
        $this->query(
            'UPDATE ' . self::TABLE . ' SET chat_id = NULL, tg_username = NULL, link_code = NULL WHERE student_id = :sid',
            [':sid' => $studentID]
        );
    }

    public function setEnabled(int $studentID, bool $enabled): void
    {
        $this->query(
            'UPDATE ' . self::TABLE . ' SET enabled = :on WHERE student_id = :sid',
            [':sid' => $studentID, ':on' => $enabled ? 'true' : 'false']
        );
    }

    /**
     * Read messages people sent to the bot and finish any pending links.
     * Called by the "Connect Telegram" page while it waits, and by the 10-minute reminder robot.
     * Returns how many accounts were linked.
     */
    public function processUpdates(): int
    {
        if (!$this->isConfigured()) {
            return 0;
        }

        $updates = $this->api('getUpdates', ['timeout' => 0, 'allowed_updates' => ['message']]);
        if (!is_array($updates) || $updates === []) {
            return 0;
        }

        $linked = 0;
        $lastUpdateId = 0;
        foreach ($updates as $update) {
            $lastUpdateId = max($lastUpdateId, (int)($update['update_id'] ?? 0));
            $message = $update['message'] ?? null;
            if (!is_array($message) || ($message['chat']['type'] ?? '') !== 'private') {
                continue;
            }

            $chatId = (string)$message['chat']['id'];
            $text = trim((string)($message['text'] ?? ''));
            $username = $message['from']['username'] ?? ($message['from']['first_name'] ?? null);

            if (preg_match('/^\/start\s+([a-f0-9]{24})$/', $text, $m)) {
                $row = $this->query(
                    'UPDATE ' . self::TABLE . '
                     SET chat_id = :chat, tg_username = :uname, link_code = NULL, code_expires = NULL, enabled = TRUE, linked_at = NOW()
                     WHERE link_code = :code AND code_expires > NOW()
                     RETURNING student_id',
                    [':chat' => $chatId, ':uname' => $username, ':code' => $m[1]]
                )->fetchColumn();

                if ($row !== false) {
                    $linked++;
                    $this->sendMessage($chatId, "✅ <b>Connected to PlanGenius!</b>\n\nYou'll get your assignment, exam and study reminders here.\nSend /stop any time to disconnect.");
                } elseif (!$this->chatIsLinked($chatId)) {
                    // Only say "expired" if this chat is not connected. (Two checks can read the same
                    // Start message at once; the first connects it, and the second must stay quiet.)
                    $this->sendMessage($chatId, "⌛ This link has expired. In PlanGenius, open <b>Notifications → Connect Telegram</b> and try again.");
                }
            } elseif ($text === '/start') {
                $this->sendMessage($chatId, "👋 To get reminders, open PlanGenius and click <b>Notifications → Connect Telegram</b>.");
            } elseif ($text === '/stop') {
                $this->query(
                    'UPDATE ' . self::TABLE . ' SET chat_id = NULL, tg_username = NULL WHERE chat_id = :chat',
                    [':chat' => $chatId]
                );
                $this->sendMessage($chatId, '🔕 Disconnected. You will no longer get PlanGenius reminders here.');
            }
        }

        // Tell Telegram these messages were handled so they are not returned again
        if ($lastUpdateId > 0) {
            $this->api('getUpdates', ['offset' => $lastUpdateId + 1, 'limit' => 1, 'timeout' => 0]);
        }

        return $linked;
    }

    // ---------------------------------------------------------------- internals

    private function chatIsLinked(string $chatId): bool
    {
        return (bool)$this->query(
            'SELECT 1 FROM ' . self::TABLE . ' WHERE chat_id = :chat LIMIT 1',
            [':chat' => $chatId]
        )->fetchColumn();
    }

    /** Call the Telegram Bot API. Returns the "result" value, or null on failure. */
    private function api(string $method, array $params): mixed
    {
        $this->lastError = '';
        if (!$this->isConfigured()) {
            $this->lastError = 'Telegram bot is not configured (TELEGRAM_BOT_TOKEN / TELEGRAM_BOT_USERNAME).';
            return null;
        }

        $ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($params),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        $data = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($data) || empty($data['ok'])) {
            // Never include the token in error messages
            $this->lastError = 'Telegram ' . $method . ' failed: ' . ($data['description'] ?? ($curlError ?: 'no response'));
            error_log('PlanGenius ' . $this->lastError);
            return null;
        }
        return $data['result'] ?? true;
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $this->ensureTable();
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }
        $exists = $this->conn->query("SELECT to_regclass('public." . self::TABLE . "') IS NOT NULL")->fetchColumn();
        if (!$exists) {
            $this->conn->exec('CREATE TABLE IF NOT EXISTS public.' . self::TABLE . ' (
                student_id   integer PRIMARY KEY,
                chat_id      bigint,
                tg_username  text,
                link_code    varchar(32) UNIQUE,
                code_expires timestamptz,
                enabled      boolean NOT NULL DEFAULT TRUE,
                linked_at    timestamptz
            )');
            $this->conn->exec('ALTER TABLE public.' . self::TABLE . ' ENABLE ROW LEVEL SECURITY');
        }
        $this->tableReady = true;
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? getenv($name);
        return is_string($value) ? trim($value) : '';
    }
}
