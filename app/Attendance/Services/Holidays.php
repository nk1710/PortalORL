<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\BadValue;
use Attendance\Branches;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Spreadsheet\Sheet;
use MedCare\Validation;
use MedCare\ValidationError;

/** Holidays, for everybody or for one branch. */
final class Holidays
{
    /** @return list<array> */
    public static function between(Db $db, string $from, string $to, ?string $branch = null): array
    {
        return $branch === null
            ? $db->all('SELECT * FROM holidays WHERE day BETWEEN ? AND ? ORDER BY day, branch', [$from, $to])
            : $db->all("SELECT * FROM holidays WHERE day BETWEEN ? AND ? AND branch IN ('', ?) ORDER BY day, branch",
                [$from, $to, $branch]);
    }

    /**
     * Adds holidays that are not in the list yet.
     *
     * @param list<array{day: string, name: string, branch: string}> $holidays
     */
    public static function add(Db $db, Actor $actor, array $holidays): int
    {
        return $db->transaction(static function () use ($db, $actor, $holidays): int {
            $added = 0;
            foreach ($holidays as $holiday) {
                if ($db->row('SELECT 1 FROM holidays WHERE day = ? AND branch = ?', [$holiday['day'], $holiday['branch']])) {
                    continue;
                }
                Payroll::requireOpen($db, $holiday['day'], $holiday['day']);
                $id = $db->insert('holidays', $holiday);
                // A holiday does not use up leave that was requested before.
                $db->run("DELETE FROM leave_days WHERE day = ? AND (? = '' OR employee_id IN "
                    . '(SELECT id FROM employees WHERE branch = ?))',
                    [$holiday['day'], $holiday['branch'], $holiday['branch']]);
                Audit::record($db, $actor, 'CREATE', 'holiday', $id, new: $holiday);
                $added++;
            }
            return $added;
        });
    }

    public static function delete(Db $db, Actor $actor, int $id): void
    {
        $holiday = $db->row('SELECT * FROM holidays WHERE id = ?', [$id]) ?? throw new NotFoundError('Holiday not found.');
        Payroll::requireOpen($db, $holiday['day'], $holiday['day']);
        $db->transaction(static function () use ($db, $actor, $holiday): void {
            $db->run('DELETE FROM holidays WHERE id = ?', [$holiday['id']]);
            Audit::record($db, $actor, 'DELETE', 'holiday', $holiday['id'], $holiday);
        });
    }

    /** Reads a list with the columns Date, Holiday and, if needed, Branch. */
    public static function read(string $file): array
    {
        $dates = ['date', 'holidaydate'];
        $names = ['holidayname', 'holiday', 'occasion', 'festival', 'name', 'event'];
        $sheet = Sheet::read($file, [...$dates, ...$names, 'branch']);
        $date = Columns::find($sheet, $dates);
        $name = Columns::find($sheet, $names);
        $branch = Columns::find($sheet, ['branch']);
        if ($date === null || $name === null) {
            throw new ValidationError('The file needs the columns "Date" and "Holiday".');
        }
        $holidays = $errors = [];
        foreach ($sheet->rows as $number => $row) {
            $text = Validation::squash(Validation::string($row[$name] ?? null));
            if ($text === '' && Validation::string($row[$date] ?? null) === '') {
                continue;
            }
            try {
                $place = Columns::branch($branch === null ? '' : Validation::string($row[$branch] ?? null));
                if ($text === '' || mb_strlen($text) > 100) {
                    throw new BadValue('The name of the holiday is missing or too long');
                }
                $holidays[] = ['day' => Validation::date($row[$date] ?? null), 'name' => $text, 'branch' => $place];
            } catch (BadValue $error) {
                $message = $error->getMessage();
                $errors[] = "Row $number: " . (str_starts_with($message, 'is ') ? "the date $message" : $message) . '.';
            }
        }
        if ($errors) {
            throw new ValidationError([...array_slice($errors, 0, 10), 'Nothing was imported.']);
        }
        return $holidays;
    }
}
