<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\AppError;
use MedCare\BadValue;
use MedCare\Db;
use MedCare\Services\Audit;
use MedCare\Spreadsheet\Sheet;
use MedCare\Validation;
use MedCare\ValidationError;

/** Import of the salary sheet of a month: monthly salary, paid days and deductions of many employees. */
final class SalaryImport
{
    /** Accepted headings, simplified. "baisc" is how the sheet of the hospital writes it. */
    private const COLUMNS = [
        'code' => ['employeeid', 'empid', 'empcode', 'employeecode'],
        'name' => ['employeename', 'name', 'fullname'],
        'gross' => ['monthlygross', 'salarymonth', 'monthlysalary', 'grosssalary', 'gross', 'salary'],
        'basic' => ['basic', 'baisc', 'basicsalary'],
        'days' => ['payabledays', 'paiddays'],
        'deduction' => ['deduction', 'otherdeduction'],
        'note' => ['justification', 'deductionfor'],
        'advance' => ['advance'],
        'working' => ['workingday', 'workingdays'],
        'off' => ['wo', 'weekoff'],
        'holidays' => ['gh', 'holidays'],
        'worked' => ['noofworkedday', 'noofworkeddays', 'workeddays'],
        'leave' => ['paidleave'],
        'ot_now' => ['currenttotalotindays', 'currenttotalot'],
        'ot_before' => ['perviousmonthot', 'previousmonthot'],
        'ot_adjusted' => ['otadjusted'],
        'da' => ['da'],
    ];
    /** Days that are kept with the payslip. They do not change the salary: only the payable days do. */
    private const KEPT = ['holidays', 'worked', 'ot_now', 'ot_before', 'ot_adjusted'];
    private const NOTE_LENGTH = 40;

    /**
     * Takes over the sheet and calculates the month. Empty cells change nothing, and nothing is changed when a
     * row has a mistake. Rows of people who are not in the list of employees are left out and returned.
     *
     * A text such as "Work From Home" instead of the working days means that the whole month is paid.
     *
     * @return array{count: int, unknown: list<string>, withoutDays: list<string>, fullMonth: list<string>}
     */
    public static function import(Db $db, Actor $actor, string $file, string $month): array
    {
        $sheet = Sheet::read($file, array_merge(...array_values(self::COLUMNS)));
        // In the register of the portal, "Basic" is what was earned and not the monthly basic salary.
        if (Columns::find($sheet, ['netsalary']) !== null) {
            throw new ValidationError('This is a salary register, not a salary sheet. Nothing was imported.');
        }
        $columns = array_map(static fn (array $names): ?int => Columns::find($sheet, $names), self::COLUMNS);
        if (($columns['code'] === null && $columns['name'] === null) || $columns['gross'] === null) {
            throw new ValidationError('The sheet needs the employee ID or name, and the monthly salary. Nothing was imported.');
        }
        return $db->transaction(static function () use ($db, $actor, $sheet, $columns, $month): array {
            Payroll::requireDraft($db, $month);
            $byCode = $byName = [];
            foreach ($db->all('SELECT id, code, name FROM employees WHERE joined_on <= ? AND (left_on IS NULL OR left_on >= ?)',
                [Month::last($month), Month::first($month)]) as $employee) {
                $byCode[mb_strtolower($employee['code'])] = $employee['id'];
                $byName[Employees::nameKey($employee['name'])][] = $employee['id'];
            }
            $seen = $entered = $unknown = $withoutDays = $fullMonth = $errors = [];
            foreach ($sheet->rows as $number => $row) {
                $cell = array_map(static fn (?int $column): mixed => $column === null ? null : ($row[$column] ?? null), $columns);
                $text = array_map(static fn (mixed $value): string => Validation::squash(Validation::string($value)), $cell);
                $label = $text['name'] !== '' ? $text['name'] : $text['code'];
                if ($label === '' || $text['gross'] === '') {
                    continue; // an empty row or a total
                }
                $ids = $text['code'] !== '' ? array_filter([$byCode[mb_strtolower($text['code'])] ?? null])
                    : ($byName[Employees::nameKey($text['name'])] ?? []);
                if (!$ids) {
                    $unknown[] = $label;
                    continue;
                }
                try {
                    if (count($ids) > 1) {
                        throw new BadValue('fits more than one employee. Please add a column "Employee ID"');
                    }
                    $id = $ids[0];
                    if (isset($seen[$id])) {
                        throw new BadValue('is in the sheet twice');
                    }
                    $seen[$id] = true;
                    $isFullMonth = $text['days'] === '' && preg_match('/[a-z]/i', $text['working']) === 1;
                    if ($isFullMonth) {
                        $cell['days'] = $text['days'] = (string) Month::days($month);
                        $fullMonth[] = $label;
                    }
                    $entered[$id] = self::setRow($db, $actor, $id, $month, $cell, $text);
                    if ($text['days'] === '') {
                        $withoutDays[] = $label;
                    }
                } catch (AppError $error) {
                    $errors[] = "Row $number ($label): " . implode(' ', $error->errors);
                } catch (BadValue $error) {
                    $errors[] = "Row $number ($label) {$error->getMessage()}.";
                }
            }
            if ($errors || !$seen) {
                throw new ValidationError([...array_slice($errors, 0, 15),
                    ...($seen ? [] : ['No employee of the sheet was found.']), 'Nothing was imported.']);
            }
            Payroll::calculate($db, $actor, $month, $entered);
            Audit::record($db, $actor, 'IMPORT', 'salary', $month, new: ['employees' => count($seen)]);
            return ['count' => count($seen), 'unknown' => $unknown, 'withoutDays' => $withoutDays,
                'fullMonth' => $fullMonth];
        });
    }

    /** Saves the monthly salary and the days of a row. Returns the values for the payslip, see Payroll::calculate(). */
    private static function setRow(Db $db, Actor $actor, int $id, string $month, array $cell, array $text): array
    {
        $read = static function (string $key, string $label, callable $parser) use ($cell, $text): ?int {
            try {
                return $text[$key] === '' ? null : $parser($cell[$key]);
            } catch (BadValue $error) {
                throw new BadValue("has a mistake in \"$label\": it {$error->getMessage()}");
            }
        };
        $gross = $read('gross', 'monthly salary', Validation::money(...));
        $basic = $read('basic', 'basic', Validation::money(...));
        $days = $read('days', 'payable days', Leaves::parseDays(...));
        $deduction = $read('deduction', 'deduction', static fn (mixed $value): int => Validation::money($value, true));
        if ($days !== null && $days > Month::days($month) * 2) {
            throw new BadValue('has more payable days than the month');
        }
        $old = Employees::salary($db, $id, $month);
        if ($old === null || $old['gross'] !== $gross || ($basic !== null && $old['basic'] !== $basic)) {
            Employees::setSalary($db, $actor, $id, $month, $gross, $basic);
        }
        $slip = $db->row('SELECT manual_halves, deduction, deduction_note, sheet, advance, advance_manual FROM payslips '
            . 'WHERE month = ? AND employee_id = ?', [$month, $id]) ?? ['manual_halves' => null, 'deduction' => 0, 'deduction_note' => '', 'sheet' => '',
                'advance' => 0, 'advance_manual' => null];
        $new = [];
        // A sheet that was downloaded has the amount of the advance register; only another one was typed.
        $advance = $read('advance', 'advance', static fn (mixed $value): int => Validation::money($value, true));
        if ($advance !== null && $advance !== $slip['advance']) {
            Advances::requireLeft($db, $id, $month, $advance);
            $new['advance_manual'] = $advance;
        }
        if ($days !== null) {
            $new['manual_halves'] = $days;
        }
        if ($deduction !== null) {
            $new['deduction'] = $deduction;
            $new['deduction_note'] = $deduction === 0 ? ''
                : mb_substr($text['note'] === '' ? 'Deduction' : $text['note'], 0, self::NOTE_LENGTH);
        }
        // A text, such as "Work From Home", is not a number of days.
        $isNumber = static fn (string $key): bool => $text[$key] !== '' && !preg_match('/[a-z]/i', $text[$key]);
        $kept = [];
        foreach (array_filter(self::KEPT, $isNumber) as $key) {
            $kept[$key] = $read($key, self::COLUMNS[$key][0], Leaves::parseDays(...));
        }
        // Days off and paid leave are numbers of the month, so the leave register shows them too.
        $numbers = [];
        if ($isNumber('off')) {
            $numbers['days_off'] = $read('off', 'WO', Leaves::parseDays(...));
        }
        if ($isNumber('leave')) {
            $dated = Leaves::dated($db, $id)[$month] ?? 0;
            $numbers['undated_leave'] = max(0, $read('leave', 'PAID LEAVE', Leaves::parseDays(...)) - $dated) ?: null;
        }
        if ($isNumber('holidays')) {
            $numbers['holidays'] = null; // those of the sheet count, see KEPT
        }
        MonthNumbers::set($db, $actor, $id, $month, $numbers);
        if ($text['da'] !== '') {
            $kept['da'] = $read('da', 'DA', static fn (mixed $value): int => Validation::money($value, true));
        }
        if ($kept) {
            $new['sheet'] = json_encode($kept + (json_decode($slip['sheet'], true) ?: []), JSON_THROW_ON_ERROR);
        }
        $before = array_intersect_key($slip, $new);
        if ($before != $new) {
            Audit::record($db, $actor, 'IMPORT', 'payslip', "$id $month", $before, $new);
        }
        return $new;
    }
}
