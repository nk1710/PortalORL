<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\BadValue;
use MedCare\Db;
use MedCare\Spreadsheet\Sheet;
use MedCare\Validation;
use MedCare\ValidationError;

/**
 * The leave register of the hospital: for every month the paid leave that somebody has, and what was taken.
 *
 * What somebody has contains the leave added in the month, but nothing that was taken in it is subtracted yet.
 */
final class LeaveRegister
{
    public const FIRST_YEAR = 2020;
    private const CODES = ['employeeid', 'empid', 'empcode', 'employeecode'];
    private const NAMES = ['name', 'employeename', 'fullname'];
    private const BALANCES = ['leavebalance', 'balance', 'balanceindays'];
    /** Headings of the months without their year. "Fab" is how the sheet of the hospital writes February. */
    private const MONTHS = ['jan' => 1, 'january' => 1, 'feb' => 2, 'february' => 2, 'fab' => 2, 'mar' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4, 'may' => 5, 'jun' => 6, 'june' => 6, 'jul' => 7, 'july' => 7, 'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9, 'oct' => 10, 'october' => 10, 'nov' => 11, 'november' => 11,
        'dec' => 12, 'december' => 12];
    private const TAKEN = 'taken';

    /**
     * One row for everybody who worked in the year. "left" is what is left now, or at the end of a past year.
     * "total" is what somebody had altogether: what is left and what was taken.
     *
     * @return list<array{employee: array, months: array<int, array>, total: int|null, taken: int, left: int|null}>
     */
    public static function year(Db $db, int $year, string $branch = '', int $department = 0): array
    {
        $rows = [];
        $last = min(Month::current(), "$year-12");
        foreach ($db->all(...Employees::search('', $branch, $department, 'all')) as $employee) {
            if ($employee['joined_on'] > "$year-12-31" || ($employee['left_on'] ?? '9999') < "$year-01-01") {
                continue;
            }
            $until = min($last, substr($employee['left_on'] ?? $last, 0, 7));
            $known = Leaves::months($db, $employee, $until);
            $taken = Leaves::taken($db, $employee['id']);
            $numbers = MonthNumbers::ofEmployee($db, $employee['id']);
            $months = [];
            $sum = 0;
            for ($number = 1; $number <= 12; $number++) {
                $month = sprintf('%d-%02d', $year, $number);
                $months[$number] = ['has' => $known[$month]['has'] ?? null, 'taken' => $taken[$month] ?? 0,
                    'is_entered' => ($numbers[$month]['leave_balance'] ?? null) !== null];
                $sum += $month <= $until ? $months[$number]['taken'] : 0;
            }
            $end = $known[$until] ?? null;
            $left = $end === null ? null : $end['has'] - $end['taken'];
            $rows[] = ['employee' => $employee, 'months' => $months, 'taken' => $sum, 'left' => $left,
                'total' => $left === null ? null : $left + $sum];
        }
        return $rows;
    }

    /**
     * One row for everybody who worked in the month. "dated" is the leave of approved requests, which is a part of
     * "taken", and "adjusted" are absences that were paid from the balance. "entered" and "undated" are the balance and
     * the leave without dates that an admin has entered, or null when they follow from the rules.
     *
     * @return list<array{employee: array, has: int|null, entered: int|null, dated: int, adjusted: int, undated: int|null, taken: int}>
     */
    public static function month(Db $db, string $month, string $branch = '', int $department = 0): array
    {
        $rows = [];
        $numbers = MonthNumbers::ofMonth($db, $month);
        foreach ($db->all(...Employees::search('', $branch, $department, 'all')) as $employee) {
            if ($employee['joined_on'] <= Month::last($month) && ($employee['left_on'] ?? '9999') >= Month::first($month)) {
                $id = $employee['id'];
                $rows[] = ['employee' => $employee, 'has' => Leaves::months($db, $employee, $month)[$month]['has'] ?? null,
                    'entered' => $numbers[$id]['leave_balance'] ?? null, 'dated' => Leaves::dated($db, $id)[$month] ?? 0,
                    'adjusted' => Leaves::adjusted($db, $id)[$month] ?? 0, 'undated' => $numbers[$id]['undated_leave'] ?? null,
                    'taken' => Leaves::taken($db, $id)[$month] ?? 0];
            }
        }
        return $rows;
    }

    /**
     * Enters the leave of a month for many employees, see MonthNumbers::save() for the result.
     *
     * @param array<int, array{has?: int|null, taken?: int|null}> $entries employee id => what somebody has (null follows
     *     the rules) and has taken (null counts the approved requests and the absences). A missing key changes nothing.
     */
    public static function saveMonth(Db $db, Actor $actor, string $month, array $entries): array
    {
        return $db->transaction(static function () use ($db, $actor, $month, $entries): array {
            $numbers = $errors = [];
            foreach ($entries as $id => $entry) {
                $numbers[$id] = array_key_exists('has', $entry) ? ['leave_balance' => $entry['has']] : [];
                if (array_key_exists('taken', $entry)) {
                    $undated = ($entry['taken'] ?? 0) - ($entry['taken'] === null ? 0 : Leaves::dated($db, $id)[$month] ?? 0);
                    if ($undated < 0) {
                        $errors[] = Employees::get($db, $id)['name'] . ': ' . days($entry['taken'] - $undated)
                            . ' day(s) of leave were approved as a request in ' . Month::name($month)
                            . '. Please take the request back instead of entering less.';
                    }
                    $numbers[$id]['undated_leave'] = $entry['taken'] === null ? null : $undated;
                }
            }
            if ($errors) {
                throw new ValidationError($errors);
            }
            return MonthNumbers::save($db, $actor, $month, $numbers);
        });
    }

    // --- Import ---------------------------------------------------------------------------

    private static function monthNumber(string $header): ?int
    {
        // A heading that is a date in Excel, such as Jan-26, arrives as "01/2026".
        return preg_match('~^(0[1-9]|1[0-2])/20[0-9]{2}$~D', trim($header), $part) ? (int) $part[1]
            : self::MONTHS[preg_replace('/[^a-z]/', '', mb_strtolower($header))] ?? null;
    }

    /** @return array<int, array{has: int, taken: int|null}> month number => columns of the sheet */
    private static function monthColumns(Sheet $sheet): array
    {
        $columns = [];
        foreach ($sheet->headers as $index => $header) {
            $number = self::monthNumber($header);
            if ($number !== null && !isset($columns[$number])) {
                $next = Sheet::simplify($sheet->headers[$index + 1] ?? '');
                $columns[$number] = ['has' => $index, 'taken' => str_starts_with($next, self::TAKEN) ? $index + 1 : null];
            }
        }
        ksort($columns);
        return $columns;
    }

    /**
     * Takes over the register of a year with the columns Name (or Employee ID), Jan, Taken, Feb, Taken and so on.
     *
     * Empty cells change nothing. A balance is only entered where the sheet differs from the rules, so later leave
     * is added as usual. Rows of people who are not in the list of employees are left out and returned.
     *
     * @return array{count: int, unknown: list<string>, notes: list<string>}
     */
    public static function import(Db $db, Actor $actor, string $file, int $year): array
    {
        $sheet = Sheet::read($file, [...self::CODES, ...self::NAMES, ...array_keys(self::MONTHS), self::TAKEN]);
        $code = Columns::find($sheet, self::CODES);
        $name = Columns::find($sheet, self::NAMES);
        $columns = self::monthColumns($sheet);
        if (($code === null && $name === null) || !$columns) {
            throw new ValidationError('The file needs the name or the employee ID, and columns such as "Jan" and "Taken".');
        }
        return $db->transaction(static function () use ($db, $actor, $sheet, $code, $name, $columns, $year): array {
            [$rows, $unknown] = self::readYear($db, $sheet, $code, $name, $columns, $year);
            $notes = [];
            foreach (array_keys($columns) as $number) {
                $month = sprintf('%d-%02d', $year, $number);
                if ($month <= Month::current()) {
                    array_push($notes, ...self::importMonth($db, $actor, $month, $rows));
                }
            }
            return ['count' => count($rows), 'unknown' => $unknown, 'notes' => $notes];
        });
    }

    /** @return array{array<int, array>, list<string>} employee id => employee and values by month, and unknown names */
    private static function readYear(Db $db, Sheet $sheet, ?int $code, ?int $name, array $columns, int $year): array
    {
        $byCode = $byName = [];
        foreach ($db->all('SELECT * FROM employees') as $employee) {
            $byCode[mb_strtolower($employee['code'])] = $employee;
            $byName[Employees::nameKey($employee['name'])][] = $employee;
        }
        $rows = $unknown = $errors = [];
        foreach ($sheet->rows as $line => $row) {
            $text = static fn (?int $column): string => $column === null ? '' : Validation::squash(Validation::string($row[$column] ?? null));
            $label = $text($name) !== '' ? $text($name) : $text($code);
            if ($label === '') {
                continue;
            }
            $found = $text($code) !== '' ? array_filter([$byCode[mb_strtolower($text($code))] ?? null])
                : ($byName[Employees::nameKey($text($name))] ?? []);
            if (!$found) {
                $unknown[] = $label;
                continue;
            }
            $employee = $found[0];
            try {
                if (count($found) > 1) {
                    throw new BadValue('fits more than one employee. Please add a column "Employee ID"');
                }
                if (isset($rows[$employee['id']])) {
                    throw new BadValue('is in the file twice');
                }
                $rows[$employee['id']] = ['employee' => $employee, 'months' => []];
                foreach ($columns as $number => $places) {
                    try {
                        $rows[$employee['id']]['months'][sprintf('%d-%02d', $year, $number)] = [
                            'has' => $text($places['has']) === '' ? null : Leaves::parseBalance($text($places['has'])),
                            'taken' => $text($places['taken']) === '' ? null : Leaves::parseDays($text($places['taken']))];
                    } catch (BadValue $error) {
                        throw new BadValue('has a mistake in ' . Month::name(sprintf('%d-%02d', $year, $number))
                            . ": it {$error->getMessage()}");
                    }
                }
            } catch (BadValue $error) {
                $errors[] = "Row $line ($label) {$error->getMessage()}.";
            }
        }
        if ($errors || !$rows) {
            throw new ValidationError([...array_slice($errors, 0, 15),
                ...($rows ? [] : ['No employee of the file was found.']), 'Nothing was imported.']);
        }
        return [$rows, $unknown];
    }

    /** Enters one month of the register. The months before must be entered already. @return list<string> notes */
    private static function importMonth(Db $db, Actor $actor, string $month, array $rows): array
    {
        $isFinal = (Payroll::month($db, $month)['status'] ?? '') === 'FINAL';
        $entries = $before = $final = $dated = [];
        foreach ($rows as $id => ['employee' => $employee, 'months' => $months]) {
            ['has' => $has, 'taken' => $taken] = $months[$month];
            if ($month < substr($employee['joined_on'], 0, 7)) {
                if ($has || $taken) {
                    $before[] = $employee['name'];
                }
                continue;
            }
            if ($taken !== null) {
                $requested = Leaves::dated($db, $id)[$month] ?? 0;
                if ($taken < $requested) {
                    $dated[] = $employee['name'];
                    $taken = $requested;
                }
                // The same number changes nothing, so absences that use up leave are still counted.
                if ($taken !== (Leaves::taken($db, $id)[$month] ?? 0)) {
                    if ($isFinal) {
                        $final[] = $employee['name'];
                    } else {
                        $entries[$id]['taken'] = $taken;
                    }
                }
            }
            if ($has !== null && $has !== (Leaves::months($db, $employee, $month)[$month]['has'] ?? null)) {
                $entries[$id]['has'] = $has;
            }
        }
        $result = self::saveMonth($db, $actor, $month, $entries);
        $title = Month::name($month);
        $list = static fn (string $text, array $names): array => $names ? ["$title: $text: " . implode(', ', $names) . '.'] : [];
        return [...$list('left out, because it is before the joining date', $before),
            ...$list('the salary is final, so the leave taken stays as it is', $final),
            ...$list('more leave was approved in requests than the file has, so the requests count', $dated),
            ...$list('the paid days of the salary were set by hand and stay as they are', $result['fixed'])];
    }

    /**
     * Sets the balance of one month from a list with the columns Employee ID and Leave balance.
     *
     * Nothing is changed when a row has a mistake. Rows without a balance are skipped.
     */
    public static function importBalances(Db $db, Actor $actor, string $file, string $month): int
    {
        $sheet = Sheet::read($file, [...self::CODES, ...self::BALANCES]);
        $code = Columns::find($sheet, self::CODES);
        $balance = Columns::find($sheet, self::BALANCES);
        if ($code === null || $balance === null) {
            throw new ValidationError('The file needs the columns "Employee ID" and "Leave balance".');
        }
        return $db->transaction(static function () use ($db, $actor, $sheet, $code, $balance, $month): int {
            $seen = $errors = [];
            foreach ($sheet->rows as $number => $row) {
                $id = Validation::squash(Validation::string($row[$code] ?? null));
                if (Validation::string($row[$balance] ?? null) === '') {
                    continue;
                }
                try {
                    $employee = $db->row('SELECT id, joined_on FROM employees WHERE code = ?', [$id])
                        ?? throw new BadValue("has the unknown employee ID '$id'");
                    if (isset($seen[$employee['id']])) {
                        throw new BadValue("has the employee ID '$id' again");
                    }
                    if ($month < substr($employee['joined_on'], 0, 7)) {
                        throw new BadValue('is for a month before the joining date');
                    }
                    $seen[$employee['id']] = true;
                    MonthNumbers::set($db, $actor, $employee['id'], $month, ['leave_balance' => Leaves::parseBalance($row[$balance])]);
                } catch (BadValue $error) {
                    $errors[] = "Row $number {$error->getMessage()}.";
                }
            }
            if ($errors || !$seen) {
                throw new ValidationError([...array_slice($errors, 0, 15), 'Nothing was imported.']);
            }
            return count($seen);
        });
    }
}
