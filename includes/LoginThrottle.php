<?php
declare(strict_types=1);

/**
 * Limits wrong-password attempts to stop password guessing.
 *
 *  - 5 failed logins for the same email within 15 minutes  -> that email is locked for 15 minutes
 *  - 30 failed logins from the same IP within 15 minutes    -> that IP is blocked for 15 minutes
 *    (stops one person trying many different emails)
 *  - A successful login clears the failures for that email.
 *
 * The same rules apply whether or not the email has an account, so the lock message
 * cannot be used to find out who is registered.
 * Failures are kept in the login_attempts table (created automatically, Row Level Security on).
 */
/** Thrown when a login is refused because of too many failed attempts (message is shown to the user). */
final class LoginLockedException extends RuntimeException
{
}

final class LoginThrottle
{
    public const MAX_PER_EMAIL = 5;
    public const MAX_PER_IP = 30;
    public const WINDOW_MINUTES = 15;
    private const TABLE = 'login_attempts';

    private bool $tableReady = false;

    public function __construct(private PDO $conn)
    {
    }

    /** Seconds until this email/IP may try again, or 0 if allowed now. */
    public function secondsLocked(string $email, string $ip): int
    {
        $this->ensureTable();
        return max(
            $this->lockSeconds('email', self::normalizeEmail($email), self::MAX_PER_EMAIL),
            $this->lockSeconds('ip', $ip, self::MAX_PER_IP)
        );
    }

    /** Record a failed login. Returns how many attempts remain for this email before it is locked. */
    public function recordFailure(string $email, string $ip): int
    {
        $this->ensureTable();
        $email = self::normalizeEmail($email);
        $this->conn->prepare('INSERT INTO ' . self::TABLE . ' (email, ip) VALUES (:email, :ip)')
            ->execute([':email' => $email, ':ip' => $ip]);

        // Occasionally remove old rows so the table stays small
        if (random_int(1, 50) === 1) {
            $this->conn->exec('DELETE FROM ' . self::TABLE . " WHERE attempted_at < NOW() - INTERVAL '1 day'");
        }

        return max(0, self::MAX_PER_EMAIL - $this->recentCount('email', $email));
    }

    /** Successful login: forget earlier failures for this email. */
    public function clear(string $email): void
    {
        $this->ensureTable();
        $this->conn->prepare('DELETE FROM ' . self::TABLE . ' WHERE email = :email')
            ->execute([':email' => self::normalizeEmail($email)]);
    }

    /** "Too many failed attempts. Try again in 12 minutes." */
    public static function lockMessage(int $seconds): string
    {
        $minutes = max(1, (int)ceil($seconds / 60));
        return 'Too many failed login attempts. Please try again in ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.';
    }

    /** Visitor IP. Render sits behind Cloudflare, so use the forwarded address when present. */
    public static function clientIp(): string
    {
        $candidates = [
            $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
            explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0],
            $_SERVER['REMOTE_ADDR'] ?? '',
        ];
        foreach ($candidates as $ip) {
            $ip = trim((string)$ip);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        return 'unknown';
    }

    private static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function recentCount(string $column, string $value): int
    {
        $stmt = $this->conn->prepare('SELECT COUNT(*) FROM ' . self::TABLE . "
            WHERE $column = :v AND attempted_at > NOW() - make_interval(mins => :w)");
        $stmt->execute([':v' => $value, ':w' => self::WINDOW_MINUTES]);
        return (int)$stmt->fetchColumn();
    }

    /** Locked until the Nth most recent failure is older than the window. */
    private function lockSeconds(string $column, string $value, int $max): int
    {
        $stmt = $this->conn->prepare('SELECT EXTRACT(EPOCH FROM (attempted_at + make_interval(mins => :w) - NOW()))
            FROM ' . self::TABLE . "
            WHERE $column = :v AND attempted_at > NOW() - make_interval(mins => :w2)
            ORDER BY attempted_at DESC
            OFFSET :skip LIMIT 1");
        $stmt->bindValue(':w', self::WINDOW_MINUTES, PDO::PARAM_INT);
        $stmt->bindValue(':w2', self::WINDOW_MINUTES, PDO::PARAM_INT);
        $stmt->bindValue(':v', $value);
        $stmt->bindValue(':skip', $max - 1, PDO::PARAM_INT);
        $stmt->execute();
        $seconds = $stmt->fetchColumn();
        return $seconds === false ? 0 : max(0, (int)ceil((float)$seconds));
    }

    private function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }
        $exists = $this->conn->query("SELECT to_regclass('public." . self::TABLE . "') IS NOT NULL")->fetchColumn();
        if (!$exists) {
            $this->conn->exec('CREATE TABLE IF NOT EXISTS public.' . self::TABLE . ' (
                id           bigserial PRIMARY KEY,
                email        text NOT NULL,
                ip           text NOT NULL,
                attempted_at timestamptz NOT NULL DEFAULT NOW()
            )');
            $this->conn->exec('CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_email_idx ON public.' . self::TABLE . ' (email, attempted_at)');
            $this->conn->exec('CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_ip_idx ON public.' . self::TABLE . ' (ip, attempted_at)');
            $this->conn->exec('ALTER TABLE public.' . self::TABLE . ' ENABLE ROW LEVEL SECURITY');
        }
        $this->tableReady = true;
    }
}
