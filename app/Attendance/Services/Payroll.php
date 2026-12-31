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
 * The salary of a month is made from its attendance and from the monthly salary of each employee, which stays the same
 * until somebody changes it. Only employees with attendance get a payslip. Absences use up the leave that somebody has
 * left, unless an admin has entered the leave or the paid days of the month.
 *
 * A month is first a draft that can be calculated again and again. When it is made final,
 * its payslips and its attendance can no longer change, and employees can see their payslip.
 */
final class Payroll
{
    public const SALARY_DAYS = ['CALENDAR' => 'Days of the month (28 to 31)', 'THIRTY' => 'Always 30 days'];
    /** Values of a payslip that an admin has entered. They stay when the month is calculated again. */
    private const ENTERED = ['addition' => 0, 'addition_note' => '', 'deduction' => 0, 'deduction_note' => '',
        'manual_halves' => null, 'sheet' => '', 'advance_manual' => null];
    /** Entries of the audit log after which the salary can be a different one */
    private const SOURCES = "'punches', 'attendance', 'leave', 'regularization', 'holiday', 'roster', 'employee', 'shift', "
        . "'settings', 'month', 'advance'";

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

    /** Throws when the salary of a month cannot be calculated. */
    public static function requireDraft(Db $db, string $month): void
    {
        if ($month > Month::current()) {
            throw new ValidationError('This month has not started yet.');
        }
        self::requireOpen($db, Month::first($month), Month::last($month));
    }

    /**
     * Calculates the payslips of a month from the attendance. What an admin has entered in them stays.
     *
     * @param array<int, array<string, mixed>> $entered employee id => new values of the payslip, see ENTERED
     * @return list<string> names of employees without a salary
     */
    public static function calculate(Db $db, Actor $actor, string $month, array $entered = []): array
    {
        return $db->transaction(static function () use ($db, $actor, $month, $entered): array {
            $withoutSalary = self::make($db, $month, $entered);
            Audit::record($db, $actor, 'CALCULATE', 'salary', $month);
            return $withoutSalary;
        });
    }

    private static function make(Db $db, string $month, array $entered = []): array
    {
        self::requireDraft($db, $month);
        return $db->transaction(static function () use ($db, $month, $entered): array {
            $settings = Settings::all($db);
            $shown = array_flip(['worked', 'paid', 'leave', 'absent', 'off', 'holidays', 'extra_halves', 'lates',
                'late_cut', 'extra', 'missing', 'auto_leave']);
            $adjusts = $settings['leave_adjusts'] && $month >= $settings['leave_adjusts_from'];
            $db->run("INSERT INTO pay_months (month, status, calculated_at, calculated_after) "
                . "VALUES (?, 'DRAFT', ?, (SELECT COALESCE(MAX(id), 0) FROM audit_log)) ON CONFLICT (month) DO UPDATE SET "
                . 'calculated_at = excluded.calculated_at, calculated_after = excluded.calculated_after', [$month, Clock::timestamp()]);
            $kept = array_column($db->all('SELECT id, employee_id, auto_leave, advance, ' . implode(', ', array_keys(self::ENTERED))
                . ' FROM payslips WHERE month = ?', [$month]), null, 'employee_id');
            $used = static fn (array $slips): array => array_filter(array_map(static fn (array $slip): array
                => array_filter([$slip['auto_leave'], $slip['advance']]), $slips));
            [$before, $after] = [$used($kept), []];
            foreach ($entered as $id => $values) {
                $kept[$id] = array_intersect_key($values, self::ENTERED) + ($kept[$id] ?? []);
            }
            $db->run('DELETE FROM payslips WHERE month = ?', [$month]);
            $withoutSalary = [];
            $days = Days::between($db, Month::first($month), Month::last($month));
            foreach (Days::monthTotals($db, $month, $days, $settings) as $id => $total) {
                $own = ($kept[$id] ?? []) + self::ENTERED;
                $manual = $own['manual_halves'];
                if (!$total['has_attendance'] && $manual === null && !$own['addition'] && !$own['deduction'] && $own['sheet'] === '') {
                    continue;
                }
                $employee = Employees::get($db, $id);
                // Somebody who joins during the month has the salary of that month.
                $salary = Employees::salary($db, $id, $month);
                if ($salary === null) {
                    $withoutSalary[] = $employee['name'];
                    continue;
                }
                // An admin can set the paid days by hand; then the salary follows that number.
                if ($manual !== null) {
                    $total['paid'] = max(0, min($manual, Month::days($month) * 2));
                } elseif ($adjusts && $total['coverable'] && $total['has_attendance'] && $total['entered_leave'] === null) {
                    $total = Days::payFromLeave($total, Leaves::available($db, $employee, $month, $total['coverable']));
                }
                $isDeducted = $month >= $settings['pf_esi_from'];
                $values = self::compute($salary, $total, Month::days($month), $settings, $isDeducted && $employee['has_pf'],
                    $isDeducted && self::isInEsi($db, $employee, $month, $salary['gross'], $settings['esi_limit']))
                    + array_intersect_key($own, self::ENTERED);
                // The salary sheet of the hospital replaces the days that the machine has counted, but not the holidays
                // that an admin has entered. Its days off and its paid leave are in the month numbers.
                $total = array_intersect_key(json_decode($own['sheet'], true) ?: [],
                    ['worked' => 1] + ($total['entered_holidays'] === null ? ['holidays' => 1] : [])) + $total;
                if ($manual !== null) {
                    $total['absent'] = max(0, Month::days($month) * 2 - $total['paid']);
                }
                // An advance is paid back as far as the salary goes.
                $due = Advances::due($db, $id, $month);
                $planned = min($own['advance_manual'] ?? $due['usual'], $due['left']);
                $values['advance'] = 0;
                $values['advance'] = max(0, min($planned, self::net($values)));
                $after[$id] = ['auto_leave' => $total['auto_leave'], 'advance' => $values['advance']];
                $details = array_intersect_key($employee, array_flip(['code', 'name', 'branch', 'department', 'designation',
                    'joined_on', 'uan', 'esi_no', 'bank_account', 'bank_ifsc', 'employment', 'daily_minutes']))
                    + ['company' => $settings['company_name'], 'days' => array_intersect_key($total, $shown)]
                    + ($due['left'] ? ['advance' => ['for' => $due['for'], 'planned' => $planned,
                        'left' => $due['left'] - $values['advance']]] : []);
                // The id stays, so an open page of the payslip still fits.
                $db->insert('payslips', $values + ['id' => $own['id'] ?? null, 'month' => $month, 'employee_id' => $id,
                    'net' => self::net($values), 'auto_leave' => $total['auto_leave'],
                    'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
            // Later months have more or less leave or advance left now, so their drafts are out of date.
            if ($before != $used($after)) {
                $db->run("UPDATE pay_months SET calculated_after = 0 WHERE month > ? AND status = 'DRAFT'", [$month]);
            }
            return $withoutSalary;
        });
    }

    /**
     * Makes the salary of months whose attendance was imported. Final and future months are left out.
     *
     * @param list<string> $months
     * @return list<string> months that have payslips now
     */
    public static function follow(Db $db, array $months): array
    {
        $made = [];
        foreach ($months as $month) {
            if ($month > Month::current() || (self::month($db, $month)['status'] ?? '') === 'FINAL') {
                continue;
            }
            $db->transaction(static function () use ($db, $month, &$made): void {
                self::make($db, $month);
                if ($db->row('SELECT 1 FROM payslips WHERE month = ?', [$month])) {
                    $made[] = $month;
                } else {
                    // Nobody has attendance in it, for example because it only has the last morning of a night shift.
                    $db->run('DELETE FROM pay_months WHERE month = ?', [$month]);
                }
            });
        }
        return $made;
    }

    /**
     * Keeps the salary of this month and of the last one up to date, so nobody has to calculate it after a change.
     * It is made as soon as there is attendance. Older drafts only change when an admin calculates them.
     */
    public static function refresh(Db $db): void
    {
        // One after the other, because the leave that is left in the last month counts in this one.
        foreach ([Month::add(Month::current(), -1), Month::current()] as $month) {
            $isNeeded = self::month($db, $month) === null
                ? $db->row('SELECT 1 FROM punches WHERE at >= ? AND at < ? UNION ALL SELECT 1 FROM corrections WHERE day BETWEEN ? AND ?',
                    [Month::first($month), Month::first(Month::add($month, 1)), Month::first($month), Month::last($month)]) !== null
                : self::isOutdated($db, $month);
            if ($isNeeded) {
                self::follow($db, [$month]);
            }
        }
    }

    /** Whether something was changed after the last calculation of a draft. */
    public static function isOutdated(Db $db, string $month): bool
    {
        $state = self::month($db, $month);
        // Until the last week of the month is over, every new day changes the salary too.
        return ($state['status'] ?? '') === 'DRAFT'
            && ($state['calculated_at'] < min(Clock::today(), Clock::addDays(Month::last($month), 7))
                || $db->row('SELECT 1 FROM audit_log WHERE id > ? AND entity IN (' . self::SOURCES . ')', [$state['calculated_after']]) !== null);
    }

    /** The last punch of a month, or null. */
    public static function lastPunch(Db $db, string $month): ?string
    {
        return $db->value('SELECT MAX(at) FROM punches WHERE at >= ? AND at < ?',
            [Month::first($month), Month::first(Month::add($month, 1))]);
    }

    /**
     * Employees of a month who have no payslip in it, because they have no attendance or no monthly salary.
     *
     * @return list<array> with "gross", which is null without a salary
     */
    public static function withoutPayslip(Db $db, string $month, string $branch = ''): array
    {
        return $db->all('SELECT e.id, e.code, e.name, e.branch, d.name AS department, (SELECT gross FROM salaries s '
            . 'WHERE s.employee_id = e.id AND s.from_month <= ? ORDER BY s.from_month DESC LIMIT 1) AS gross '
            . 'FROM employees e JOIN departments d ON d.id = e.department_id WHERE e.joined_on <= ? '
            . "AND (e.left_on IS NULL OR e.left_on >= ?) AND (? = '' OR e.branch = ?) "
            . 'AND NOT EXISTS (SELECT 1 FROM payslips p WHERE p.employee_id = e.id AND p.month = ?) '
            . 'ORDER BY e.name COLLATE NOCASE, e.id',
            [$month, Month::last($month), Month::first($month), $branch, $branch, $month]);
    }

    private static function net(array $slip): int
    {
        return $slip['basic_pay'] + $slip['hra_pay'] + $slip['special_pay'] + $slip['extra_pay'] + $slip['addition']
            - $slip['pf'] - $slip['esi'] - $slip['advance'] - $slip['deduction'];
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
            'deductions' => $slip['pf'] + $slip['esi'] + $slip['advance'] + $slip['deduction']] + $slip;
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
            if (isset($slip['details']['advance'])) {
                self::make($db, $slip['month']); // the salary can pay back more or less of the advance now
            }
        });
    }

    /**
     * Sets the paid days of one payslip by hand, or clears it (null) to use the attendance again.
     * The salary is then recalculated: gross is shared over the full days of the month.
     */
    public static function setManualDays(Db $db, Actor $actor, int $id, ?int $halves): void
    {
        $slip = self::slip($db, $id);
        self::saveTable($db, $actor, $slip['month'], paidDays: [$slip['employee_id'] => $halves]);
    }

    /**
     * Saves the changes of the salary table and calculates the month again.
     *
     * The monthly salary, PF and ESIC are saved with the employee, so they also count for later months. Days off,
     * holidays and paid days count for this month only; null counts them from the attendance. Paid days also make a
     * payslip for somebody without attendance.
     *
     * @param array<int, array{has_pf?: int, has_esi?: int}> $choices employee id => values
     * @param array<int, int|null> $daysOff employee id => halves
     * @param array<int, int> $gross employee id => paise per month
     * @param array<int, int|null> $paidDays employee id => halves
     * @param array<int, int|null> $holidays employee id => halves
     * @param array<int, int|null> $advances employee id => paise to deduct in this month; null deducts the usual amount
     * @return list<string> names of employees whose paid days stay although their days off or holidays have changed
     */
    public static function saveTable(Db $db, Actor $actor, string $month, array $choices = [], array $daysOff = [],
                                     array $gross = [], array $paidDays = [], array $holidays = [], array $advances = []): array
    {
        return $db->transaction(static function () use ($db, $actor, $month, $choices, $daysOff, $gross, $paidDays, $holidays,
                                                        $advances): array {
            self::requireDraft($db, $month);
            $slips = array_column(self::slips($db, $month), null, 'employee_id');
            foreach (array_intersect_key($choices, $slips) as $id => $values) {
                Employees::update($db, $actor, $id, array_intersect_key($values, ['has_pf' => 1, 'has_esi' => 1]));
            }
            foreach ($gross as $id => $amount) {
                Employees::changeGross($db, $actor, $id, $month, $amount);
            }
            $entered = [];
            foreach ($paidDays as $id => $halves) {
                $old = $slips[$id]['manual_halves'] ?? null;
                if ($halves === $old) {
                    continue;
                }
                $employee = Employees::get($db, $id);
                if ($halves !== null && ($halves < 0 || $halves > Month::days($month) * 2)) {
                    throw new ValidationError("{$employee['name']}: the paid days must be between 0 and " . Month::days($month) . '.');
                }
                $entered[$id] = ['manual_halves' => $halves];
                Audit::record($db, $actor, 'MANUAL_DAYS', 'payslip', "{$employee['code']} $month",
                    ['manual_halves' => $old], ['manual_halves' => $halves]);
            }
            $typed = $entered;
            foreach (array_intersect_key($advances, $slips) as $id => $amount) {
                if ($amount !== $slips[$id]['advance_manual']) {
                    Advances::requireLeft($db, $id, $month, $amount ?? 0);
                    $entered[$id]['advance_manual'] = $amount;
                    Audit::record($db, $actor, 'ADVANCE', 'payslip', "{$slips[$id]['details']['code']} $month",
                        ['advance_manual' => $slips[$id]['advance_manual']], ['advance_manual' => $amount]);
                }
            }
            $numbers = [];
            foreach (['days_off' => $daysOff, 'holidays' => $holidays] as $key => $column) {
                foreach (array_intersect_key($column, $slips) as $id => $halves) {
                    $numbers[$id][$key] = $halves;
                }
            }
            $result = MonthNumbers::save($db, $actor, $month, $numbers);
            if ($entered || !$result['count']) {
                self::calculate($db, $actor, $month, $entered);
            }
            return array_values(array_diff_key($result['fixed'], $typed));
        });
    }

    /** Things an admin should look at before the month is made final. */
    public static function warnings(Db $db, string $month): array
    {
        $warnings = [];
        $slips = self::slips($db, $month);
        $lastPunch = Punches::lastOfMachine($db, Month::first($month), Month::first(Month::add($month, 1)));
        $count = static fn (callable $test): int => count(array_filter($slips, $test));
        if (Settings::all($db)['count_days'] === 'TIME'
                && $missing = $count(static fn (array $slip): bool => $slip['details']['days']['missing'] > 0)) {
            $warnings[] = "$missing employee(s) have days with only one punch. These days count as absent until they are corrected.";
        }
        if ($lastPunch !== null && $lastPunch < Month::last($month) && Clock::today() > Month::last($month)) {
            $warnings[] = 'The last punch of the machine in this month is from ' . Clock::displayDate($lastPunch)
                . '. Please check that the punches of the whole month are imported.';
        }
        if ($empty = $count(static fn (array $slip): bool => $slip['paid_halves'] === 0)) {
            $warnings[] = "$empty employee(s) have no paid day.";
        }
        if ($small = $count(static fn (array $slip): bool => $slip['advance'] < ($slip['details']['advance']['planned'] ?? 0))) {
            $warnings[] = "$small salary(s) are too small for the whole amount of the advance. The rest is deducted later.";
        }
        if ($twice = array_filter($slips, static fn (array $slip): bool => $slip['advance'] && $slip['deduction']
                && preg_match('/adva/i', $slip['deduction_note']))) {
            $warnings[] = 'Please check that the advance is not deducted twice, from the advance register and as another deduction: '
                . implode(', ', array_map(static fn (array $slip): string => $slip['details']['name'], $twice)) . '.';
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
        $remote = (int) $db->value("SELECT COUNT(*) FROM mobile_punches WHERE status = 'PENDING' AND at >= ? AND at < ?",
            [Month::first($month), Month::first(Month::add($month, 1))]);
        if ($remote) {
            $warnings[] = "$remote remote punch(es) of this month wait for approval. They do not count yet.";
        }
        if (self::isOutdated($db, $month)) {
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
        $for = $slip['details']['advance']['for'] ?? '';
        $deductions = ['Provident fund (PF)' => $slip['pf'], 'ESIC' => $slip['esi']]
            + array_filter(['Advance' . ($for === '' ? '' : ": $for") => $slip['advance'],
                $note('deduction', 'Deduction') . ' (deduction)' => $slip['deduction']]);
        return [$earnings, $deductions];
    }

    public static function branchLabel(array $slip): string
    {
        return Branches::label($slip['details']['branch']);
    }
}
