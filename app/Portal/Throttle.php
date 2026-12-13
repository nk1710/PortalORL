<?php
declare(strict_types=1);

namespace Portal;

/**
 * Slows down password guessing. Failures are counted in a small database of
 * their own, so restoring a backup does not clear them.
 */
final class Throttle
{
    private const WINDOW = 15 * 60;
    /** One user name from one address, one user name from anywhere, one address. */
    private const LIMITS = ['pair' => 5, 'name' => 30, 'ip' => 60];

    private \PDO $pdo;

    public function __construct(private string $area)
    {
        $this->pdo = new \PDO('sqlite:' . Paths::folder() . '/security.db', null, null,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 10]);
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS failures (id INTEGER PRIMARY KEY, '
            . 'key TEXT NOT NULL, happened_at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_failures ON failures (key, happened_at)');
    }

    /** Minutes to wait, or 0 when a login may be tried. */
    public function minutesLeft(string $username): int
    {
        $wait = 0;
        foreach ($this->keys($username) as $kind => $key) {
            // The attempt that has to leave the window before another one is allowed.
            $query = $this->pdo->prepare('SELECT happened_at FROM failures WHERE key = ? AND happened_at > ? '
                . 'ORDER BY happened_at DESC LIMIT 1 OFFSET ' . (self::LIMITS[$kind] - 1));
            $query->execute([$key, time() - self::WINDOW]);
            $oldest = $query->fetchColumn();
            if ($oldest !== false) {
                $wait = max($wait, (int) $oldest + self::WINDOW - time());
            }
        }
        return intdiv($wait + 59, 60);
    }

    public function failed(string $username): void
    {
        $this->pdo->prepare('DELETE FROM failures WHERE happened_at <= ?')->execute([time() - self::WINDOW]);
        $insert = $this->pdo->prepare('INSERT INTO failures (key, happened_at) VALUES (?, ?)');
        foreach ($this->keys($username) as $key) {
            $insert->execute([$key, time()]);
        }
    }

    public function succeeded(string $username): void
    {
        $this->pdo->prepare('DELETE FROM failures WHERE key = ?')->execute([$this->keys($username)['pair']]);
    }

    private function keys(string $username): array
    {
        $name = hash('sha256', mb_strtolower(trim($username)));
        $ip = Request::ip();
        return ['pair' => "$this->area|pair|$name|$ip", 'name' => "$this->area|name|$name",
                'ip' => "$this->area|ip|$ip"];
    }
}
