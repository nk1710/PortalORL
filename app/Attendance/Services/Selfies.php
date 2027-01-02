<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\CashBook;
use MedCare\Upload;
use MedCare\ValidationError;
use Portal\Paths;

/** Photos that employees take when they mark the attendance. Only admins and supervisors see them. */
final class Selfies
{
    public const MAX_MB = 4;
    /** Older ones are deleted, because nobody needs them after the salary is paid. */
    public const KEEP_DAYS = 90;

    /** Saves the photo and returns the name of its file. */
    public static function store(Upload $upload): string
    {
        if (CashBook::proofType($upload->firstBytes(16)) !== 'jpg') {
            throw new ValidationError('The selfie could not be read. Please take it again.');
        }
        $file = bin2hex(random_bytes(16)) . '.jpg';
        $upload->moveTo(self::path($file));
        if (@getimagesize(self::path($file)) === false) {
            self::delete($file);
            throw new ValidationError('The selfie could not be read. Please take it again.');
        }
        return $file;
    }

    public static function delete(string $file): void
    {
        if ($file !== '' && is_file(self::path($file))) {
            unlink(self::path($file));
        }
    }

    /** Path of the photo of a punch. */
    public static function file(array $punch): string
    {
        return $punch['selfie'] !== '' && is_file(self::path($punch['selfie'])) ? self::path($punch['selfie'])
            : throw new NotFoundError('There is no selfie of this punch any more.');
    }

    private static function path(string $file): string
    {
        return Paths::folder('attendance/selfies') . "/$file";
    }

    /** @return int number of photos that were deleted */
    public static function deleteOld(Db $db): int
    {
        $old = $db->all("SELECT id, selfie FROM mobile_punches WHERE selfie <> '' AND at < ?",
            [Clock::addDays(Clock::today(), -self::KEEP_DAYS)]);
        foreach ($old as $punch) {
            self::delete($punch['selfie']);
            $db->update('mobile_punches', $punch['id'], ['selfie' => '']);
        }
        return count($old);
    }
}
