<?php
declare(strict_types=1);

namespace MedCare;

use MedCare\Services\Backup;
use MedCare\Services\CentralAdmin;
use Portal\Paths;
use Portal\SetupProblem;

/**
 * The database file of one pharmacy branch.
 *
 * Every request holds a shared lock while it uses the file. Replacing the file needs
 * the exclusive lock, so no request can write to a file that is being replaced.
 */
final class Store
{
    public readonly string $branch;
    public readonly string $file;
    private ?Db $db = null;
    /** @var resource */
    private $lock;

    public function __construct(?string $branch = null)
    {
        $missing = array_filter(['pdo_sqlite', 'mbstring', 'zip', 'xmlreader'],
            static fn (string $name): bool => !extension_loaded($name));
        if ($missing) {
            throw new SetupProblem('Please switch on these PHP extensions in the hosting panel: '
                . implode(', ', $missing));
        }
        $branch ??= Branches::current();
        Branches::setCurrent($branch);
        $this->branch = $branch;
        $folder = Paths::folder("medcare/$branch");
        $this->file = "$folder/medstore.db";
        $this->lock = fopen("$folder/medstore.lock", 'c');
        flock($this->lock, LOCK_SH);
        $this->open();
    }

    private function open(): void
    {
        $this->db = new Db($this->file);
        $version = $this->db->version();
        if ($version < Db::latestVersion()) {
            if ($version > 0) {
                Backup::create($this->db, 'before-update');
            }
            $this->db->migrate();
        }
        CentralAdmin::syncToBranch($this->db, $this->branch);
    }

    public function db(): Db
    {
        return $this->db ?? throw new \LogicException('The database is closed');
    }

    /** Puts another database in place of the current one. $prepare runs when nobody else uses it. */
    public function replaceWith(string $newFile, callable $prepare): void
    {
        // Two restores at once would wait for each other, so the shared lock is given up first.
        flock($this->lock, LOCK_UN);
        flock($this->lock, LOCK_EX);
        try {
            $prepare($this->db());
            $this->db = null;
            // A rename is complete or does not happen at all.
            rename($newFile, $this->file);
        } finally {
            flock($this->lock, LOCK_SH);
            $this->open();
        }
    }

    public static function backupFolder(): string
    {
        return Paths::folder('medcare/' . Branches::current() . '/backups');
    }

    /** Excel files waiting for the user to confirm an import. */
    public static function uploadFolder(): string
    {
        return Paths::folder('medcare/' . Branches::current() . '/uploads');
    }
}
