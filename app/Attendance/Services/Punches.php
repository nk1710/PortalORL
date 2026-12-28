<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Spreadsheet\Sheet;
use MedCare\Validation;
use MedCare\ValidationError;

/**
 * Import of the Excel report of the biometric machine.
 *
 * Every row needs the ID of the employee and a date. The times can be one per row, an "in"
 * and an "out" column, or a list of all punches of the day.
 *
 * A report of a month can also have one row per employee and one column per day, with all punches
 * of the day in one cell. Its dates follow from the period above the table.
 */
final class Punches
{
    private const ID = ['employeecode', 'empcode', 'ecode', 'employeeid', 'empid', 'employeeno', 'empno', 'enrollno',
        'enrollnumber', 'enrollid', 'biometricid', 'biometriccode', 'userid', 'usercode', 'deviceuserid', 'acno',
        'badgenumber', 'personid', 'cardno', 'code', 'id', 'no'];
    private const DATE = ['datetime', 'logdatetime', 'punchdatetime', 'punchdate', 'logdate', 'attendancedate', 'attdate',
        'date', 'checktime', 'punchtime', 'logtime', 'timestamp'];
    private const TIME = ['punchtime', 'logtime', 'time', 'checktime'];
    private const IN = ['intime', 'in', 'actualin', 'actin', 'ain', 'timein', 'checkin', 'clockin', 'firstin', 'punchin',
        'firstpunch', 'arrivaltime', 'arrival'];
    private const OUT = ['outtime', 'out', 'actualout', 'actout', 'aout', 'timeout', 'checkout', 'clockout', 'lastout',
        'punchout', 'lastpunch', 'departuretime', 'departure'];
    private const LIST = ['punchrecords', 'punchrecord', 'punches', 'allpunches', 'records'];
    private const TIME_PATTERN = '/(?<![0-9:])([0-9]{1,2}):([0-9]{2})(?::[0-9]{2})?(?:\.[0-9]+)?(?:\s*([ap])\.?m)?/i';

    private const PERIOD_PATTERN = '~([0-9]{1,4}[/.-][0-9]{1,2}[/.-][0-9]{1,4})\s*(?:\~|-|–|to)\s*([0-9]{1,4}[/.-][0-9]{1,2}[/.-][0-9]{1,4})~iu';

    /**
     * "from" and "to" are the days of the new punches. "months" are all open months of the file with punches of employees.
     *
     * @return array{added: int, known: int, from: ?string, to: ?string, months: list<string>, warnings: list<string>}
     */
    public static function import(Db $db, Actor $actor, string $file, string $name, bool $monthFirst): array
    {
        [$rows, $bad] = self::read($file, $monthFirst);
        $employees = self::codes($db);
        $final = array_column($db->all("SELECT month FROM pay_months WHERE status = 'FINAL'"), 'month', 'month');
        return $db->transaction(static function () use ($db, $actor, $name, $rows, $bad, $employees, $final): array {
            $import = $db->insert('punch_imports', ['file_name' => $name, 'username' => $actor->username,
                'created_at' => Clock::timestamp()]);
            $result = ['added' => 0, 'known' => 0, 'from' => null, 'to' => null, 'months' => [], 'warnings' => []];
            $unknown = $closed = $months = [];
            foreach ($rows as [$code, $at]) {
                $id = $employees[self::simplify($code)] ?? null;
                $month = substr($at, 0, 7);
                if ($id === null) {
                    $unknown[$code] = true;
                    continue;
                }
                if (isset($final[$month])) {
                    $closed[$month] = true;
                    continue;
                }
                $months[$month] = true;
                if ($db->row('SELECT 1 FROM punches WHERE employee_id = ? AND at = ?', [$id, $at])) {
                    $result['known']++;
                } else {
                    $db->insert('punches', ['employee_id' => $id, 'at' => $at, 'import_id' => $import]);
                    $result['added']++;
                    $day = substr($at, 0, 10);
                    $result['from'] = min($result['from'] ?? $day, $day);
                    $result['to'] = max($result['to'] ?? $day, $day);
                }
            }
            if ($unknown) {
                $codes = array_map(strval(...), array_keys($unknown));
                $result['warnings'][] = count($codes) . ' biometric ID(s) belong to no employee, so their punches were left '
                    . 'out: ' . implode(', ', array_slice($codes, 0, 30)) . (count($codes) > 30 ? ' …' : '')
                    . '. Enter the IDs at the employees and import the file again.';
            }
            foreach (array_keys($closed) as $month) {
                $result['warnings'][] = 'The salary of ' . Month::name($month) . ' is final, so punches of this month were left out.';
            }
            if ($bad) {
                $result['warnings'][] = count($bad) . ' row(s) could not be read: ' . implode(' ', array_slice($bad, 0, 5));
            }
            if (!$result['added']) {
                $db->run('DELETE FROM punch_imports WHERE id = ?', [$import]);
            }
            Audit::record($db, $actor, 'IMPORT', 'punches', $import, new: ['file' => $name]
                + array_diff_key($result, ['months' => 1, 'warnings' => 1]));
            ksort($months);
            return ['months' => array_keys($months)] + $result;
        });
    }

    /** Machines often write "00012" for 12. */
    private static function simplify(string $code): string
    {
        $code = mb_strtolower(trim($code));
        return ltrim($code, '0') ?: $code;
    }

    /** @return array<string, int> biometric or employee ID => id */
    private static function codes(Db $db): array
    {
        $codes = [];
        foreach ($db->all('SELECT id, code, device_code FROM employees') as $employee) {
            // The biometric ID wins when both kinds of ID look the same.
            $codes += [self::simplify($employee['code']) => $employee['id']];
        }
        foreach ($db->all("SELECT id, device_code FROM employees WHERE device_code <> ''") as $employee) {
            $codes[self::simplify($employee['device_code'])] = $employee['id'];
        }
        return $codes;
    }

    /** @return array{list<array{string, string}>, list<string>} punches as [ID, time], and rows with a mistake */
    public static function read(string $file, bool $monthFirst): array
    {
        $sheet = Sheet::read($file, [...self::ID, ...self::DATE, ...self::TIME, ...self::IN, ...self::OUT, ...self::LIST]);
        $id = Columns::find($sheet, self::ID);
        $date = Columns::find($sheet, self::DATE);
        $in = Columns::find($sheet, self::IN);
        $out = Columns::find($sheet, self::OUT);
        $list = Columns::find($sheet, self::LIST);
        $time = Columns::find($sheet, self::TIME);
        $dayColumns = $id !== null && $date === null ? self::dayColumns($sheet, $monthFirst) : [];
        if ($id === null || ($date === null && !$dayColumns)) {
            throw new ValidationError(['The columns for employee ID and date were not found, so nothing was imported.',
                'Headings of the file: ' . implode(', ', array_slice($sheet->headers, 0, 25)) . '.',
                'Please send a sample of this report, so the import can be adapted to it.']);
        }
        $punches = $bad = [];
        $latest = date('Y-m-d H:i', time() + 86400);
        $add = static function (string $code, string $day, string $clock) use (&$punches, $latest): void {
            if ("$day $clock" > $latest || $day < '2015-01-01') {
                throw new BadValue('has the date ' . Clock::displayDate($day) . ', please check the order of day and month');
            }
            $punches["$code|$day $clock"] = [$code, "$day $clock"];
        };
        foreach ($sheet->rows as $number => $row) {
            $code = Validation::squash(Validation::string($row[$id] ?? null));
            if ($code === '' || ($date !== null && Validation::string($row[$date] ?? null) === '')) {
                continue;
            }
            try {
                foreach ($dayColumns as $column => $day) {
                    // A cell only has the punches of its own day, also those of a night shift.
                    foreach (self::times($row[$column] ?? null) as $clock) {
                        $add($code, $day, $clock);
                    }
                }
                if ($dayColumns) {
                    continue;
                }
                $day = self::day($row[$date], $monthFirst);
                $found = [];
                if ($list !== null) {
                    $found = self::times($row[$list] ?? null);
                }
                if (!$found && ($in !== null || $out !== null)) {
                    foreach ([$in, $out] as $column) {
                        // Machines write 00:00 when there was no punch.
                        $found = [...$found, ...array_diff(self::times($column === null ? null : ($row[$column] ?? null)), ['00:00'])];
                    }
                } elseif (!$found && $list === null) {
                    $hasOwnColumn = $time !== null && $time !== $date;
                    $found = self::times($row[$hasOwnColumn ? $time : $date] ?? null);
                    if (!$found || (!$hasOwnColumn && $found === ['00:00'])) {
                        throw new BadValue('has no time');
                    }
                }
                $previous = '';
                foreach ($found as $clock) {
                    // Times that go back belong to the next morning of a night shift.
                    $day = $previous !== '' && $clock < $previous ? Clock::addDays($day, 1) : $day;
                    $previous = $clock;
                    $add($code, $day, $clock);
                }
            } catch (BadValue $error) {
                $bad[] = "Row $number {$error->getMessage()}.";
            }
        }
        if (!$punches) {
            throw new ValidationError(['No punches were found in this file.', ...array_slice($bad, 0, 5)]);
        }
        return [array_values($punches), $bad];
    }

    /**
     * Columns of a report that has one column per day, such as "1" to "31".
     *
     * @return array<int, string> column => date, or an empty list for other reports
     */
    private static function dayColumns(Sheet $sheet, bool $monthFirst): array
    {
        $numbers = array_map(intval(...), array_filter($sheet->headers,
            static fn (string $header): bool => preg_match('/^(0?[1-9]|[12][0-9]|3[01])$/D', $header) === 1));
        if (!$numbers) {
            return [];
        }
        $titles = implode(' ', array_map(Validation::string(...), array_merge(...$sheet->titles)));
        if (!preg_match(self::PERIOD_PATTERN, $titles, $period)) {
            throw new ValidationError('This report has one column per day, but its period, such as "01/10/2026 ~ 31/10/2026", '
                . 'was not found above the table. Nothing was imported.');
        }
        try {
            [$day, $last] = [self::day($period[1], $monthFirst), self::day($period[2], $monthFirst)];
        } catch (BadValue) {
            throw new ValidationError("The period $period[0] of this report is not valid. Please check the order of day and month.");
        }
        $columns = [];
        foreach ($numbers as $column => $number) {
            // The period can start in the middle of a month, so 31 can be followed by 1.
            while ((int) substr($day, 8) !== $number && $day <= $last) {
                $day = Clock::addDays($day, 1);
            }
            if ($day > $last) {
                throw new ValidationError("The day columns of this report do not fit its period $period[0]. Nothing was imported.");
            }
            $columns[$column] = $day;
            $day = Clock::addDays($day, 1);
        }
        return $columns;
    }

    private static function day(mixed $value, bool $monthFirst): string
    {
        if (is_string($value)) {
            $value = trim((string) preg_replace(['/T(?=[0-9]{2}:)/', self::TIME_PATTERN], ' ', $value));
            if ($monthFirst) {
                $value = preg_replace('~^([0-9]{1,2})([/.-])([0-9]{1,2})\2~', '$3$2$1$2', $value);
            }
        }
        return Validation::date($value);
    }

    /** @return list<string> all times in a cell, such as "08:05" */
    private static function times(mixed $value): array
    {
        if ($value instanceof \DateTimeInterface) {
            return [$value->format('H:i')];
        }
        if (is_float($value) && $value > 0 && $value < 1) {
            return [gmdate('H:i', (int) round($value * 86400))]; // a time without a time format
        }
        $times = [];
        preg_match_all(self::TIME_PATTERN, Validation::string($value), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $hour = (int) $match[1];
            $half = strtolower($match[3] ?? '');
            if ($half !== '' && $hour <= 12) {
                $hour = $hour % 12 + ($half === 'p' ? 12 : 0);
            }
            if ($hour < 24 && (int) $match[2] < 60) {
                $times[] = sprintf('%02d:%s', $hour, $match[2]);
            }
        }
        return $times;
    }

    /** The last imported punch from one day until before another, or null. Punches of the phone are left out. */
    public static function lastOfMachine(Db $db, string $from, string $before): ?string
    {
        return $db->value('SELECT MAX(at) FROM punches WHERE at >= ? AND at < ? '
            . 'AND import_id NOT IN (SELECT id FROM punch_imports WHERE is_mobile = 1)', [$from, $before]);
    }

    /** @return list<array> the last imports with the number and the period of their punches */
    public static function imports(Db $db): array
    {
        return $db->all('SELECT i.*, COUNT(p.at) AS punches, MIN(p.at) AS first, MAX(p.at) AS last FROM punch_imports i '
            . 'LEFT JOIN punches p ON p.import_id = i.id WHERE i.is_mobile = 0 GROUP BY i.id ORDER BY i.id DESC LIMIT 20');
    }

    /** Removes the punches that one file has added. @return list<string> their months */
    public static function undo(Db $db, Actor $actor, int $id): array
    {
        return $db->transaction(static function () use ($db, $actor, $id): array {
            $import = $db->row('SELECT i.*, MIN(p.at) AS first, MAX(p.at) AS last FROM punch_imports i '
                . 'LEFT JOIN punches p ON p.import_id = i.id WHERE i.id = ? AND i.is_mobile = 0 GROUP BY i.id', [$id])
                ?? throw new NotFoundError('This import no longer exists.');
            if ($import['first'] !== null) {
                Payroll::requireOpen($db, substr($import['first'], 0, 10), substr($import['last'], 0, 10));
            }
            $months = array_column($db->all('SELECT DISTINCT substr(at, 1, 7) AS month FROM punches WHERE import_id = ? ORDER BY 1',
                [$id]), 'month');
            $db->run('DELETE FROM punches WHERE import_id = ?', [$id]);
            $db->run('DELETE FROM punch_imports WHERE id = ?', [$id]);
            Audit::record($db, $actor, 'UNDO_IMPORT', 'punches', $id, ['file' => $import['file_name']]);
            return $months;
        });
    }
}
