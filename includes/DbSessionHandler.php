<?php
declare(strict_types=1);

/**
 * Stores PHP login sessions in the Supabase (PostgreSQL) database instead of
 * files on disk, so students stay logged in when Render restarts or redeploys
 * (Render's free disk is wiped on every restart).
 *
 * The table is created automatically on first use. Row Level Security is
 * turned on with no policies, so the table cannot be read through Supabase's
 * public API — only this PHP code (connecting as the database owner) can use it.
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private const TABLE = 'php_sessions';

    /** @var callable(): PDO */
    private $connect;
    private ?PDO $pdo = null;
    private bool $tableReady = false;

    /** @param callable(): PDO $connect Opens the database connection only when a session is actually used */
    public function __construct(callable $connect)
    {
        $this->connect = $connect;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $row = $this->run(
            'SELECT data FROM ' . self::TABLE . ' WHERE id = :id AND expires_at > NOW()',
            [':id' => $id]
        )->fetchColumn();

        if (!is_string($row) || $row === '') {
            return '';
        }

        $decoded = base64_decode($row, true);
        return $decoded === false ? '' : $decoded;
    }

    public function write(string $id, string $data): bool
    {
        $this->run(
            'INSERT INTO ' . self::TABLE . ' (id, data, expires_at)
             VALUES (:id, :data, NOW() + make_interval(secs => :ttl))
             ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, expires_at = EXCLUDED.expires_at',
            [':id' => $id, ':data' => base64_encode($data), ':ttl' => $this->lifetime()]
        );
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->run('DELETE FROM ' . self::TABLE . ' WHERE id = :id', [':id' => $id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->run('DELETE FROM ' . self::TABLE . ' WHERE expires_at <= NOW()')->rowCount();
    }

    /** Rejects unknown/expired IDs so a new ID is issued (protects against session fixation). */
    public function validateId(string $id): bool
    {
        return (bool)$this->run(
            'SELECT 1 FROM ' . self::TABLE . ' WHERE id = :id AND expires_at > NOW()',
            [':id' => $id]
        )->fetchColumn();
    }

    /** Called when session data did not change: just extend the expiry. */
    public function updateTimestamp(string $id, string $data): bool
    {
        $this->run(
            'UPDATE ' . self::TABLE . ' SET expires_at = NOW() + make_interval(secs => :ttl) WHERE id = :id',
            [':id' => $id, ':ttl' => $this->lifetime()]
        );
        return true;
    }

    private function lifetime(): int
    {
        return max(600, (int)ini_get('session.gc_maxlifetime'));
    }

    private function run(string $sql, array $params = []): PDOStatement
    {
        $this->pdo ??= ($this->connect)();

        try {
            $this->ensureTable();
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            error_log('PlanGenius session store error: ' . $e->getMessage());
            throw $e;
        }
    }

    private function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }

        $exists = $this->pdo->query("SELECT to_regclass('public." . self::TABLE . "') IS NOT NULL")->fetchColumn();
        if (!$exists) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS public.' . self::TABLE . ' (
                id         varchar(128) PRIMARY KEY,
                data       text        NOT NULL DEFAULT \'\',
                expires_at timestamptz NOT NULL
            )');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS ' . self::TABLE . '_expires_idx ON public.' . self::TABLE . ' (expires_at)');
            $this->pdo->exec('ALTER TABLE public.' . self::TABLE . ' ENABLE ROW LEVEL SECURITY');
        }

        $this->tableReady = true;
    }
}
