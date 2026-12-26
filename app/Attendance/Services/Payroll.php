<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use Attendance\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Units;
use MedCare\ValidationError;

/**
 * Monthly salaries.
 *
 * A month is first a draft that can be calculated again and again. When it is made final,
 * its payslips and its attendance can no longer change, and employees can see their payslip.
 */
final class Payroll
{
    public const SALARY_DAYS = ['CALENDAR' => 'Days of the month (28 to 31)', 'THIRTY' => 'Always 30 days'];

    /** Throws when the salary of one of the months is final. */
    public static function requireOpen(Db $db, string $from, string $to): void
    {
        $month = $db->value("SELECT month FROM pay_months WHERE status = 'FINAL' AND month BETWEEN ? AND ? ORDER BY month",
            [substr($from, 0, 7), substr($to, 0, 7)]);
        if ($month !== null) {
            throw new ValidationError('The salary of ' . Month::name($month) . ' is final, so its attendance cannot be changed.');
        }
    }

    public static function month(Db $db, string $month): ?array
    {
        return $db->row('SELECT * FROM pay_months WHERE month = ?', [$month]);
    }

    /** @return list<array> months with their number of payslips and total, newest first */
    public static function months(Db $db): array
    {
        return $db->all('SELECT m.*, COUNT(p.id) AS employees, COALESCE(SUM(p.net), 0) AS net FROM pay_months m '
            . 'LEFT JOIN payslips p ON p.month = m.month GROUP BY m.month ORDER BY m.month DESC');
    }

    /**
     * Salary of one employee for one month.
     *
     * @param array $total result of Days::totals()
     * @param array{gross: int, basic: int} $salary
     * @param bool $isInEsi whether ESIC applies to this salary
     */
    public static function compute(array $salary, array $total, int $monthDays, array $settings, bool $hasPf,
                                   bool $isInEsi): array
    {
        $paid = $total['paid'];
        $all = $monthDays * 2;
        if ($settings['salary_days'] === 'THIRTY') {
            // Every unpaid day costs 1/30, so a full month is always the full salary.
            $paid = $paid === 0 ? 0 : max(0, 60 - ($all - $paid));
            $all = 60;
        }
        $earned = static fn (int $amount, int $halves): int => Units::roundToRupee(Units::divideHalfUp($amount * $halves, $all));
        $share = static fn (int $amount, int $rate): int => Units::divideHalfUp($amount * $rate, Units::RATE_SCALE);
        $gross = $earned($salary['gross'], $paid);
        $basic = min($gross, $earned($salary['basic'], $paid));
        $hra = min($gross - $basic, $earned($share($salary['basic'], $settings['hra_rate']), $paid));
        $extra = $earned($share($salary['gross'], $settings['off_work_percent'] * 100), $total['extra_halves']);
        $pf = $hasPf ? Units::roundToRupee($share(min($basic, $settings['pf_ceiling']), $settings['pf_rate'])) : 0;
        // ESIC contributions are rounded up to the next rupee.
        $esi = static fn (int $rate): int => $isInEsi
            ? intdiv(($gross + $extra) * $rate + Units::RATE_SCALE * 100 - 1, Units::RATE_SCALE * 100) * 100 : 0;
        return ['gross' => $salary['gross'], 'total_halves' => $all, 'paid_halves' => $paid, 'basic_pay' => $basic,
            'hra_pay' => $hra, 'special_pay' => $gross - $basic - $hra, 'extra_pay' => $extra, 'pf' => $pf,
            'esi' => $esi($settings['esi_employee_rate']), 'employer_pf' => $pf,
            'employer_esi' => $esi($settings['esi_employer_rate'])];
    }

    /**
     * ESIC applies up to a limit of the gross salary. Somebody whose salary rises above it
     * stays insured until the end of the half year (April to September, October to March).
     */
    private static function isInEsi(Db $db, array $employee, string $month, int $gross, int $limit): bool
    {
        if (!$employee['has_esi']) {
            return false;
        }
        $number = (int) substr($month, 5);
        $periodStart = $number >= 4 && $number <= 9 ? substr($month, 0, 5) . '04'
            : ($number >= 10 ? substr($month, 0, 5) . '10' : Month::add(substr($month, 0, 5) . '01', -3));
        $start = max($periodStart, substr($employee['joined_on'], 0, 7));
        $before = Employees::salary($db, $employee['id'], $start);
        return $gross <= $limit || ($before !== null && $before['gross'] <= $limit);
    }

    /**
     * Calculates the payslips of a month from the attendance. Additions and deductions stay.
     *
     * @return list<string> names of employees without a salary
     */
    public static function calculate(Db $db, Actor $actor, string $month): array
    {
        if ($month > Month::current()) {
            throw new ValidationError('This month has not started yet.');
        }
        self::requireOpen($db, Month::first($month), Month::last($month));
        return $db->transaction(static function () use ($db, $actor, $month): array {
            $settings = Settings::all($db);
            $shown = array_flip(['worked', 'paid', 'leave', 'absent', 'off', 'holidays', 'extra_halves', 'lates',
                'late_cut', 'extra', 'missing']);
            $db->run('INSERT INTO pay_months (month, status, calculated_at) VALUES (?, \'DRAFT\', ?) '
                . 'ON CONFLICT (month) DO UPDATE SET calculated_at = excluded.calculated_at', [$month, Clock::timestamp()]);
            $adjustments = array_column($db->all('SELECT employee_id, addition, addition_note, deduction, deduction_note, '
                . 'manual_halves, sheet FROM payslips WHERE month = ?', [$month]), null, 'employee_id');
            $db->run('DELETE FROM payslips WHERE month = ?', [$month]);
            $withoutSalary = [];
            $days = Days::between($db, Month::first($month), Month::last($month));
            foreach (Days::monthTotals($db, $month, $days, $settings) as $id => $total) {
                $employee = Employees::get($db, $id);
                // Somebody who joins during the month has the salary of that month.
                $salary = Employees::salary($db, $id, $month);
                if ($salary === null) {
                    $withoutSalary[] = $employee['name'];
                    continue;
                }
                // An admin can set the paid days by hand; then the salary follows that number.
                $manual = $adjustments[$id]['manual_halves'] ?? null;
                if ($manual !== null) {
                    $total['paid'] = max(0, min((int) $manual, Month::days($month) * 2));
                }
                $isDeducted = $month >= $settings['pf_esi_from'];
                $values = self::compute($salary, $total, Month::days($month), $settings, $isDeducted && $employee['has_pf'],
                    $isDeducted && self::isInEsi($db, $employee, $month, $salary['gross'], $settings['esi_limit']));
                $values += ['addition' => 0, 'addition_note' => '', 'deduction' => 0, 'deduction_note' => '',
                    'manual_halves' => null, 'sheet' => ''];
                $values = array_replace($values, array_diff_key($adjustments[$id] ?? [], ['employee_id' => 1]));
                // The salary sheet of the hospital replaces the days that the machine has counted. Its days off and
                // its paid leave are in the month numbers.
                $total = array_intersect_key(json_decode($values['sheet'], true) ?: [], ['worked' => 1, 'holidays' => 1]) + $total;
                if ($manual !== null) {
                    $total['absent'] = max(0, Month::days($month) * 2 - $total['paid']);
                }
                $details = array_intersect_key($employee, array_flip(['code', 'name', 'branch', 'department', 'designation',
                    'joined_on', 'uan', 'esi_no', 'bank_account', 'bank_ifsc']))
                    + ['company' => $settings['company_name'], 'days' => array_intersect_key($total, $shown)];
                $db->insert('payslips', $values + ['month' => $month, 'employee_id' => $id, 'net' => self::net($values),
                    'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
            Audit::record($db, $actor, 'CALCULATE', 'salary', $month);
            return $withoutSalary;
        });
    }

    private static function net(array $slip): int
    {
        return $slip['basic_pay'] + $slip['hra_pay'] + $slip['special_pay'] + $slip['extra_pay'] + $slip['addition']
            - $slip['pf'] - $slip['esi'] - $slip['deduction'];
    }

    /** @return list<array> payslips with their details, sorted by name */
    public static function slips(Db $db, string $month, string $branch = ''): array
    {
        $slips = array_map(self::decode(...), $db->all('SELECT p.*, m.status FROM payslips p JOIN pay_months m '
            . 'ON m.month = p.month WHERE p.month = ?', [$month]));
        if ($branch !== '') {
            $slips = array_filter($slips, static fn (array $slip): bool => $slip['details']['branch'] === $branch);
        }
        usort($slips, static fn (array $a, array $b): int
            => strcasecmp($a['details']['name'], $b['details']['name']) ?: $a['id'] <=> $b['id']);
        return $slips;
    }

    public static function slip(Db $db, int $id): array
    {
        $slip = $db->row('SELECT p.*, m.status FROM payslips p JOIN pay_months m ON m.month = p.month WHERE p.id = ?', [$id]);
        return $slip ? self::decode($slip) : throw new NotFoundError('Payslip not found.');
    }

    /** Final payslips of one employee, newest first. */
    public static function slipsOf(Db $db, int $employeeId): array
    {
        return array_map(self::decode(...), $db->all("SELECT p.*, m.status FROM payslips p JOIN pay_months m "
            . "ON m.month = p.month WHERE p.employee_id = ? AND m.status = 'FINAL' ORDER BY p.month DESC", [$employeeId]));
    }

    private static function decode(array $slip): array
    {
        return ['details' => json_decode($slip['details'], true, 8, JSON_THROW_ON_ERROR),
            'earnings' => $slip['basic_pay'] + $slip['hra_pay'] + $slip['special_pay'] + $slip['extra_pay'] + $slip['addition'],
            'deductions' => $slip['pf'] + $slip['esi'] + $slip['deduction']] + $slip;
    }

    /** Bonus, arrears, advance and similar amounts of one payslip. */
    public static function adjust(Db $db, Actor $actor, int $id, array $values): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $values): void {
            $slip = self::slip($db, $id);
            self::requireOpen($db, Month::first($slip['month']), Month::last($slip['month']));
            foreach (['addition', 'deduction'] as $key) {
                if ($values[$key] && $values["{$key}_note"] === '') {
                    throw new ValidationError("Please write what the $key is for. It is printed on the payslip.");
                }
            }
            $db->update('payslips', $id, $values + ['net' => self::net($values + $slip)]);
            Audit::record($db, $actor, 'ADJUST', 'payslip', "{$slip['details']['code']} {$slip['month']}",
                array_intersect_key($slip, $values), $values);
        });
    }

    /**
     * Sets the paid days of one payslip by hand, or clears it (null) to use the attendance again.
     * The salary is then recalculated: gross is shared over the full days of the month.
     */
    public static function setManualDays(Db $db, Actor $actor, int $id, ?int $halves): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $halves): void {
            $slip = self::slip($db, $id);
            self::requireOpen($db, Month::first($slip['month']), Month::last($slip['month']));
            if ($halves !== null && ($halves < 0 || $halves > Month::days($slip['month']) * 2)) {
                throw new ValidationError('The paid days must be between 0 and ' . Month::days($slip['month']) . '.');
            }
            $db->update('payslips', $id, ['manual_halves' => $halves]);
            Audit::record($db, $actor, 'MANUAL_DAYS', 'payslip', "{$slip['details']['code']} {$slip['month']}",
                ['manual_halves' => $slip['manual_halves'] ?? null], ['manual_halves' => $halves]);
            self::calculate($db, $actor, $slip['month']);
        });
    }

    /**
     * Switches PF and ESIC on or off for employees, enters their days off, and calculates the month again.
     * PF and ESIC are saved with the employee, so they also count for later months. Days off count for this month.
     *
     * @param array<int, array{has_pf: int, has_esi: int}> $choices employee id => values
     * @param array<int, int|null> $daysOff employee id => halves, or null to count them from the attendance
     * @return list<string> names of employees whose paid days stay, because they were set by hand
     */
    public static function saveTable(Db $db, Actor $actor, string $month, array $choices, array $daysOff = []): array
    {
        return $db->transaction(static function () use ($db, $actor, $month, $choices, $daysOff): array {
            self::requireOpen($db, Month::first($month), Month::last($month));
            $known = array_column(self::slips($db, $month), 'employee_id', 'employee_id');
            foreach (array_intersect_key($choices, $known) as $id => $values) {
                Employees::update($db, $actor, $id, ['has_pf' => $values['has_pf'], 'has_esi' => $values['has_esi']]);
            }
            $result = MonthNumbers::save($db, $actor, $month, array_map(
                static fn (?int $halves): array => ['days_off' => $halves], array_intersect_key($daysOff, $known)));
            if (!$result['count']) {
                self::calculate($db, $actor, $month);
            }
            return $result['fixed'];
        });
    }

    /** Things an admin should look at before the month is made final. */
    public static function warnings(Db $db, string $month): array
    {
        $warnings = [];
        $slips = self::slips($db, $month);
        $calculated = self::month($db, $month)['calculated_at'] ?? '';
        $count = static fn (callable $test): int => count(array_filter($slips, $test));
        if ($missing = $count(static fn (array $slip): bool => $slip['details']['days']['missing'] > 0)) {
            $warnings[] = "$missing employee(s) have days with only one punch. These days count as absent until they are corrected.";
        }
        if ($empty = $count(static fn (array $slip): bool => $slip['paid_halves'] === 0)) {
            $warnings[] = "$empty employee(s) have no paid day. Please check that the punches of the whole month are imported.";
        }
        if ($negative = $count(static fn (array $slip): bool => $slip['net'] < 0)) {
            $warnings[] = "$negative payslip(s) are below zero, because the deduction is larger than the salary.";
        }
        $range = [Month::last($month), Month::first($month)];
        $open = (int) $db->value("SELECT (SELECT COUNT(*) FROM leave_requests WHERE status = 'PENDING' AND from_day <= ? "
            . "AND to_day >= ?) + (SELECT COUNT(*) FROM regularizations WHERE status = 'PENDING' AND day <= ? AND day >= ?)",
            [...$range, ...$range]);
        if ($open) {
            $warnings[] = "$open request(s) of this month are not decided yet.";
        }
        $changed = (string) $db->value("SELECT MAX(created_at) FROM audit_log WHERE entity IN ('punches', 'attendance', "
            . "'leave', 'regularization', 'holiday', 'roster', 'employee', 'shift', 'settings', 'month')");
        if ($changed > $calculated) {
            $warnings[] = 'Attendance, employees or settings were changed after the last calculation. Please calculate again.';
        }
        return $warnings;
    }

    public static function finalize(Db $db, Actor $actor, string $month): void
    {
        if (Clock::today() <= Month::last($month)) {
            throw new ValidationError('The salary can be made final when the month is over.');
        }
        $db->transaction(static function () use ($db, $actor, $month): void {
            if ((self::month($db, $month)['status'] ?? '') !== 'DRAFT') {
                throw new ValidationError('Please calculate the salary first.');
            }
            $slips = self::slips($db, $month);
            if (!$slips) {
                throw new ValidationError('There are no payslips in this month.');
            }
            if (min(array_column($slips, 'net')) < 0) {
                throw new ValidationError('A payslip is below zero. Please correct its deduction first.');
            }
            $db->run("UPDATE pay_months SET status = 'FINAL', finalized_by = ?, finalized_at = ? WHERE month = ?",
                [$actor->username, Clock::timestamp(), $month]);
            Audit::record($db, $actor, 'FINALIZE', 'salary', $month,
                new: ['payslips' => count($slips), 'net' => array_sum(array_column($slips, 'net'))]);
        });
    }

    public static function reopen(Db $db, Actor $actor, string $month, string $reason): void
    {
        $reason = Audit::requireReason($reason);
        $db->transaction(static function () use ($db, $actor, $month, $reason): void {
            if ((self::month($db, $month)['status'] ?? '') !== 'FINAL') {
                throw new ValidationError('This month is not final.');
            }
            $db->run("UPDATE pay_months SET status = 'DRAFT', finalized_by = '', finalized_at = NULL WHERE month = ?", [$month]);
            Audit::record($db, $actor, 'REOPEN', 'salary', $month, reason: $reason);
        });
    }

    /** Amounts of a payslip as they are printed: [earnings, deductions], each label => paise. */
    public static function lines(array $slip): array
    {
        $note = static fn (string $key, string $label): string => $slip["{$key}_note"] !== '' ? $slip["{$key}_note"] : $label;
        $earnings = ['Basic' => $slip['basic_pay'], 'HRA' => $slip['hra_pay'], 'Special allowance' => $slip['special_pay']]
            + array_filter(['Work on days off and holidays' => $slip['extra_pay'],
                $note('addition', 'Addition') . ' (addition)' => $slip['addition']]);
        $deductions = ['Provident fund (PF)' => $slip['pf'], 'ESIC' => $slip['esi']]
            + array_filter([$note('deduction', 'Deduction') . ' (deduction)' => $slip['deduction']]);
        return [$earnings, $deductions];
    }

    public static function branchLabel(array $slip): string
    {
        return Branches::label($slip['details']['branch']);
    }
}
