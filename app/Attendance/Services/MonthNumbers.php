<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\Db;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/**
 * Numbers that an admin enters for a month by hand, in halves: days off, holidays, paid leave without dates,
 * and the leave balance. Without a number (null), it follows from the attendance and the rules.
 *
 * Paid leave that is entered, also none (0), stays. Without a number, absences use up the leave that is left.
 */
final class MonthNumbers
{
    private const BLANK = ['days_off' => null, 'holidays' => null, 'undated_leave' => null, 'leave_balance' => null];
    /** These change the salary, so they cannot change when the month is final. */
    private const PAID = ['days_off' => 1, 'holidays' => 1, 'undated_leave' => 1];

    /** @return array<int, array<string, int|null>> employee id => numbers */
    public static function ofMonth(Db $db, string $month): array
    {
        return array_column($db->all('SELECT * FROM month_numbers WHERE month = ?', [$month]), null, 'employee_id');
    }

    /** @return array<string, array<string, int|null>> month => numbers */
    public static function ofEmployee(Db $db, int $employeeId): array
    {
        return array_column($db->all('SELECT * FROM month_numbers WHERE employee_id = ? ORDER BY month', [$employeeId]),
            null, 'month');
    }

    /** Enters numbers of one employee, without calculating the salary. Returns whether anything has changed. */
    public static function set(Db $db, Actor $actor, int $employeeId, string $month, array $values): bool
    {
        $values = array_intersect_key($values, self::BLANK);
        return $db->transaction(static function () use ($db, $actor, $employeeId, $month, $values): bool {
            $employee = Employees::get($db, $employeeId);
            $old = $db->row('SELECT days_off, holidays, undated_leave, leave_balance FROM month_numbers WHERE employee_id = ? AND month = ?',
                [$employeeId, $month]) ?? self::BLANK;
            $changed = array_filter($values, static fn (?int $value, string $key): bool => $old[$key] !== $value,
                ARRAY_FILTER_USE_BOTH);
            if (!$changed) {
                return false;
            }
            if ($month < substr($employee['joined_on'], 0, 7)) {
                throw new ValidationError("{$employee['name']} joined after " . Month::name($month) . '.');
            }
            if ($paid = array_intersect_key($changed, self::PAID)) {
                Payroll::requireOpen($db, Month::first($month), Month::last($month));
                if (min(0, ...array_values($paid)) < 0 || max(0, ...array_values($paid)) > Month::days($month) * 2) {
                    throw new ValidationError("{$employee['name']}: the days must be between 0 and " . Month::days($month) . '.');
                }
            }
            $new = $changed + $old;
            $db->run('DELETE FROM month_numbers WHERE employee_id = ? AND month = ?', [$employeeId, $month]);
            if (array_filter($new, is_int(...))) {
                $db->insert('month_numbers', ['employee_id' => $employeeId, 'month' => $month] + $new);
            }
            $shown = static fn (array $numbers): array => array_map(
                static fn (?int $value): string => $value === null ? 'not entered' : days($value), $numbers);
            Audit::record($db, $actor, 'NUMBERS', 'month', "{$employee['code']} $month",
                $shown(array_intersect_key($old, $changed)), $shown($changed));
            return true;
        });
    }

    /**
     * Enters numbers of many employees for one month, and calculates its salary again if there is one.
     *
     * Paid days that came with a salary sheet or were set by hand follow the new numbers as long as they are the
     * sum of the days, as in the sheet of the hospital. Otherwise they stay.
     *
     * @param array<int, array<string, int|null>> $numbers employee id => numbers
     * @return array{count: int, fixed: array<int, string>} changed employees, and those whose paid days stay: id => name
     */
    public static function save(Db $db, Actor $actor, string $month, array $numbers): array
    {
        return $db->transaction(static function () use ($db, $actor, $month, $numbers): array {
            $isDraft = (Payroll::month($db, $month)['status'] ?? '') === 'DRAFT';
            $slips = static fn (): array => array_column(Payroll::slips($db, $month), null, 'employee_id');
            $before = $isDraft ? $slips() : [];
            $changed = $fixed = [];
            foreach ($numbers as $id => $values) {
                if (self::set($db, $actor, $id, $month, $values)) {
                    $changed[$id] = true;
                }
            }
            if ($changed && $isDraft) {
                Payroll::calculate($db, $actor, $month);
                $entered = [];
                foreach (array_intersect_key($slips(), $changed, $before) as $id => $slip) {
                    $manual = $slip['manual_halves'];
                    [$old, $new] = [self::sum($before[$id]), self::sum($slip)];
                    if ($manual === null || $old === $new) {
                        continue;
                    }
                    $limit = max($manual, self::employedHalves(Employees::get($db, $id), $month));
                    if (min($limit, $old) !== $manual) {
                        $fixed[$id] = $slip['details']['name'];
                    } elseif (min($limit, $new) !== $manual) {
                        $entered[$id] = ['manual_halves' => min($limit, $new)];
                    }
                }
                if ($entered) {
                    Payroll::calculate($db, $actor, $month, $entered);
                }
            }
            return ['count' => count($changed), 'fixed' => $fixed];
        });
    }

    /** Payable days of a payslip, added up as in the salary sheet of the hospital. */
    private static function sum(array $slip): int
    {
        $days = $slip['details']['days'];
        return $days['worked'] + $days['off'] + $days['holidays'] + $days['leave']
            + ((json_decode($slip['sheet'], true) ?: [])['ot_adjusted'] ?? 0);
    }

    private static function employedHalves(array $employee, string $month): int
    {
        $from = max(Month::first($month), $employee['joined_on']);
        $to = min(Month::last($month), $employee['left_on'] ?? Month::last($month));
        return $to < $from ? 0 : ((int) substr($to, 8) - (int) substr($from, 8) + 1) * 2;
    }
}
