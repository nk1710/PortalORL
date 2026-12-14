<?php
declare(strict_types=1);

namespace MedCare;

use PDO;

/** SQLite connection, transactions and versioned migrations. */
final class Db
{
    private const MIGRATIONS = __DIR__ . '/migrations';

    private PDO $pdo;
    private bool $inTransaction = false;

    /** @param string $migrations folder with the structure of the database; each module has its own */
    public function __construct(public readonly string $file, private string $migrations = self::MIGRATIONS)
    {
        $this->pdo = new PDO("sqlite:$file", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    private function query(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach (array_values($params) as $index => $value) {
            // The type matters: SQLite sorts every text after every number.
            $statement->bindValue($index + 1, $value, match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value), is_bool($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            });
        }
        $statement->execute();
        return $statement;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    public function row(string $sql, array $params = []): ?array
    {
        $statement = $this->query($sql, $params);
        $row = $statement->fetch();
        $statement->closeCursor();
        return $row === false ? null : $row;
    }

    /** The first column of the first row, or null. */
    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->row($sql, $params);
        return $row === null ? null : reset($row);
    }

    public function run(string $sql, array $params = []): void
    {
        $this->query($sql, $params)->closeCursor();
    }

    /** Inserts one row and returns its id. Table and column names come from the code. */
    public function insert(string $table, array $values): int
    {
        $this->run("INSERT INTO $table (" . implode(', ', array_keys($values)) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')', $values);
        return (int) $this->pdo->lastInsertId();
    }

    /** Changes one row. Table and column names come from the code. */
    public function update(string $table, int $id, array $values): void
    {
        $columns = implode(', ', array_map(static fn (string $key): string => "$key = ?", array_keys($values)));
        $this->run("UPDATE $table SET $columns WHERE id = ?", [...array_values($values), $id]);
    }

    /** Commits everything in the function, or nothing. Nested use joins the outer one. */
    public function transaction(callable $action): mixed
    {
        if ($this->inTransaction) {
            return $action();
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->inTransaction = true;
        try {
            $result = $action();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // SQLite has already rolled back, for example because the disk is full.
            }
            throw $error;
        } finally {
            $this->inTransaction = false;
        }
    }

    public function isInTransaction(): bool
    {
        return $this->inTransaction;
    }

    /** Writes a complete, consistent copy of the database to a new file. */
    public function copyTo(string $file): void
    {
        if (version_compare((string) $this->value('SELECT sqlite_version()'), '3.27', '>=')) {
            $this->run('VACUUM INTO ?', [$file]);
            return;
        }
        // Nobody can write while this transaction is open, so the file does not change.
        $this->transaction(fn (): bool => copy($this->file, $file));
    }

    public function isHealthy(): bool
    {
        return $this->value('PRAGMA integrity_check') === 'ok';
    }

    /** @return array<int, string> version => file */
    private static function migrations(string $folder): array
    {
        $files = [];
        foreach (glob("$folder/*.sql") ?: [] as $file) {
            $files[(int) basename($file)] = $file;
        }
        ksort($files);
        return $files;
    }

    public static function latestVersion(string $folder = self::MIGRATIONS): int
    {
        return (int) array_key_last(self::migrations($folder));
    }

    public function version(): int
    {
        $table = $this->row("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schema_version'");
        return $table ? (int) $this->value('SELECT COALESCE(MAX(version), 0) FROM schema_version') : 0;
    }

    /** Applies every pending migration, each in its own transaction. */
    public function migrate(): void
    {
        if ($this->version() > self::latestVersion($this->migrations)) {
            throw new ValidationError('The database was created by a newer version of the application.');
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_version ('
            . 'version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL)');
        // Rebuilding a table needs foreign keys off; they are checked before each commit.
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            foreach (self::migrations($this->migrations) as $number => $file) {
                $this->transaction(function () use ($number, $file): void {
                    // Checked here, because another request may have done it meanwhile.
                    if ($number <= $this->version()) {
                        return;
                    }
                    $this->pdo->exec((string) file_get_contents($file));
                    $this->insert('schema_version', ['version' => $number, 'applied_at' => Clock::timestamp()]);
                    if ($this->row('PRAGMA foreign_key_check')) {
                        throw new \RuntimeException("Migration $number breaks a foreign key");
                    }
                });
            }
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /** Builds a LIKE pattern for use with ESCAPE '\'. */
    public static function like(string $text): string
    {
        return '%' . addcslashes($text, '\\%_') . '%';
    }
}
