<?php
declare(strict_types=1);

namespace Attendance;

use MedCare\Clock;
use MedCare\Db;
use Portal\Paths;
use Portal\SetupProblem;

/** The database of attendance and salary, and its daily backups. It is separate from the pharmacy. */
final class Store
{
    private const MIGRATIONS = __DIR__ . '/migrations';
    private const KEEP_BACKUPS = 60;

    public static function open(): Db
    {
        $missing = array_filter(['pdo_sqlite', 'mbstring', 'zip', 'xmlreader'],
            static fn (string $name): bool => !extension_loaded($name));
        if ($missing) {
            throw new SetupProblem('Please switch on these PHP extensions in the hosting panel: '
                . implode(', ', $missing));
        }
        $db = new Db(Paths::folder('attendance') . '/attendance.db', self::MIGRATIONS);
        $version = $db->version();
        if ($version < Db::latestVersion(self::MIGRATIONS)) {
            if ($version > 0) {
                self::backUp($db, 'before-update');
            }
            $db->migrate();
        }
        return $db;
    }

    public static function backUp(Db $db, string $kind): string
    {
        $folder = Paths::folder('attendance/backups');
        $file = "$folder/attendance-" . date('Ymd-His') . "-$kind.db";
        $partial = $file . '.' . bin2hex(random_bytes(4)) . '.part';
        try {
            $db->copyTo($partial);
            rename($partial, $file);
        } finally {
            if (is_file($partial)) {
                unlink($partial);
            }
        }
        $files = glob("$folder/attendance-*.db") ?: [];
        rsort($files);
        foreach (array_slice($files, self::KEEP_BACKUPS) as $old) {
            @unlink($old);
        }
        return $file;
    }

    /** @return bool whether this is the first call of the day */
    public static function backUpDaily(Db $db): bool
    {
        $today = str_replace('-', '', Clock::today());
        if (!glob(Paths::folder('attendance/backups') . "/attendance-$today-*-daily.db")) {
            self::backUp($db, 'daily');
            return true;
        }
        return false;
    }

    /** Path for a new file that is deleted after the download. */
    public static function temporaryFile(string $type): string
    {
        return Paths::folder('attendance/temporary') . '/' . bin2hex(random_bytes(16)) . ".$type";
    }
}
