<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Store;
use MedCare\Upload;
use MedCare\ValidationError;
use Portal\Log;

/** Backups of the database: daily, by hand, uploaded, and before every restore or update. */
final class Backup
{
    private const KEEP = 30;
    private const NAME = '/^medstore-([0-9]{8}-[0-9]{6})-(daily|manual|uploaded|before-restore|before-update)\.db$/D';

    /** @return list<array{name: string, created_at: string, kind: string, size: int}> newest first */
    public static function all(): array
    {
        $result = [];
        foreach (glob(Store::backupFolder() . '/medstore-*.db') ?: [] as $file) {
            if (preg_match(self::NAME, basename($file), $part)) {
                $result[] = [
                    'name' => basename($file), 'kind' => $part[2], 'size' => (int) filesize($file),
                    'created_at' => \DateTimeImmutable::createFromFormat('Ymd-His', $part[1])->format('Y-m-d H:i:s'),
                ];
            }
        }
        usort($result, static fn (array $a, array $b): int => $b['name'] <=> $a['name']);
        return $result;
    }

    /** Full path of a backup in the list. Any other name is refused. */
    public static function find(string $name): string
    {
        if (!in_array($name, array_column(self::all(), 'name'), true)) {
            throw new NotFoundError('This backup no longer exists.');
        }
        return Store::backupFolder() . "/$name";
    }

    private static function newFile(string $kind): string
    {
        for ($time = time(); ; $time++) {
            $file = Store::backupFolder() . '/medstore-' . date('Ymd-His', $time) . "-$kind.db";
            if (!file_exists($file)) {
                return $file;
            }
        }
    }

    public static function create(Db $db, string $kind): string
    {
        $file = self::newFile($kind);
        $partial = $file . '.' . bin2hex(random_bytes(4)) . '.part'; // a partial file never looks like a backup
        try {
            $db->copyTo($partial);
            rename($partial, $file);
        } finally {
            if (is_file($partial)) {
                unlink($partial);
            }
        }
        foreach (array_slice(self::all(), self::KEEP) as $old) {
            @unlink(Store::backupFolder() . "/{$old['name']}");
        }
        Log::info('Backup ' . basename($file) . ' created');
        return $file;
    }

    public static function createManual(Db $db, Actor $actor): string
    {
        $name = basename(self::create($db, 'manual'));
        Audit::record($db, $actor, 'BACKUP', 'database', $name);
        return $name;
    }

    /** Creates today's automatic backup unless it exists already. */
    public static function runDaily(Db $db): void
    {
        $today = str_replace('-', '', Clock::today());
        if (!glob(Store::backupFolder() . "/medstore-$today-*-daily.db")) {
            self::create($db, 'daily');
        }
    }

    /** Adds a backup file from another computer to the list. It can then be restored. */
    public static function upload(Db $db, Actor $actor, Upload $upload): string
    {
        $file = self::newFile('uploaded');
        $partial = "$file.part";
        try {
            $upload->moveTo($partial);
            self::open($partial);
            rename($partial, $file);
        } finally {
            if (is_file($partial)) {
                unlink($partial);
            }
        }
        Audit::record($db, $actor, 'BACKUP_UPLOAD', 'database', basename($file));
        return basename($file);
    }

    /** Opens a copy of a backup, checks it and upgrades it to the current version. */
    private static function open(string $file): Db
    {
        $damaged = new ValidationError('This file is damaged or is not a MedStore or MedCare backup. '
            . 'Nothing was changed.');
        if (file_get_contents($file, false, null, 0, 16) !== "SQLite format 3\0") {
            throw $damaged;
        }
        try {
            $db = new Db($file);
            if (!$db->isHealthy() || !$db->version() || !Users::isSetupDone($db)) {
                throw $damaged;
            }
            $db->migrate();
            return $db;
        } catch (\PDOException) {
            throw $damaged;
        }
    }

    /**
     * Replaces all data with a backup.
     *
     * The backup is checked and upgraded as a separate copy first. The current data
     * is saved as a "before-restore" backup, so a restore can be undone.
     */
    public static function restore(Store $store, Actor $actor, string $name, string $pin, string $reason): void
    {
        $reason = Audit::requireReason($reason);
        $chosen = self::find($name);
        Pin::verify($store->db(), $pin);

        $copy = $store->file . '.' . bin2hex(random_bytes(4)) . '.new';
        try {
            copy($chosen, $copy);
            $source = self::open($copy);
            Audit::record($source, $actor, 'RESTORE', 'database', $name, reason: $reason);
            unset($source);
            $store->replaceWith($copy, static fn (Db $current): string => self::create($current, 'before-restore'));
        } finally {
            if (is_file($copy)) {
                unlink($copy);
            }
        }
        Log::info("Database restored from $name");
    }
}
