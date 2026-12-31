<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Units;
use MedCare\ValidationError;

/**
 * The advance register: who has taken an advance, why, and how much of it the salaries have deducted.
 *
 * What was deducted is only in the payslips. It pays off the oldest advance of an employee first.
 */
final class Advances
{
    public const REASON_LENGTH = 200;

    /** What payslips have deducted, without the open months from $before on. */
    private static function deducted(Db $db, int $employeeId, ?string $before = null): int
    {
        return (int) $db->value('SELECT COALESCE(SUM(p.advance), 0) FROM payslips p JOIN pay_months m ON m.month = p.month '
            . "WHERE p.employee_id = ? AND (? IS NULL OR p.month < ? OR m.status = 'FINAL')", [$employeeId, $before, $before]);
    }

    /**
     * Shares what was deducted among the advances of one employee.
     *
     * @param list<array> $advances
     * @return list<array> the same with "deducted" and "left", oldest first
     */
    private static function share(array $advances, int $deducted): array
    {
        usort($advances, static fn (array $a, array $b): int
            => [$a['from_month'], $a['day'], $a['id']] <=> [$b['from_month'], $b['day'], $b['id']]);
        foreach ($advances as $index => $advance) {
            $part = min($advance['amount'], $deducted);
            $deducted -= $part;
            $advances[$index] += ['deducted' => $part, 'left' => $advance['amount'] - $part];
        }
        return $advances;
    }

    /**
     * What the payslip of a month has to deduct.
     *
     * @return array{left: int, usual: int, for: string} what is left before this month, the usual amount of the month,
     *     and the reasons
     */
    public static function due(Db $db, int $employeeId, string $month): array
    {
        $open = array_filter(self::share($db->all('SELECT * FROM advances WHERE employee_id = ?', [$employeeId]),
            self::deducted($db, $employeeId, $month)),
            static fn (array $advance): bool => $advance['left'] > 0 && $advance['from_month'] <= $month);
        return ['left' => array_sum(array_column($open, 'left')),
            'usual' => array_sum(array_map(static fn (array $advance): int
                => min($advance['left'], $advance['monthly'] ?? $advance['left']), $open)),
            'for' => implode(', ', array_unique(array_column($open, 'reason')))];
    }

    /** Throws when more is entered for a month than what is left. */
    public static function requireLeft(Db $db, int $employeeId, string $month, int $amount): void
    {
        $left = self::due($db, $employeeId, $month)['left'];
        if ($amount > $left) {
            throw new ValidationError(Employees::get($db, $employeeId)['name'] . ': only ' . Units::formatMoney($left)
                . ' of an advance is left in the advance register, so ' . Units::formatMoney($amount) . ' cannot be deducted.');
        }
    }

    /** @return list<array> advances with the employee, "deducted" and "left", newest first */
    public static function all(Db $db, string $text = '', bool $isOpenOnly = false): array
    {
        $groups = [];
        foreach ($db->all("SELECT a.*, e.code, e.name, e.branch, d.name AS department FROM advances a "
            . "JOIN employees e ON e.id = a.employee_id JOIN departments d ON d.id = e.department_id "
            . "WHERE e.name LIKE ? ESCAPE '\\' OR e.code LIKE ? ESCAPE '\\'", [Db::like($text), Db::like($text)]) as $advance) {
            $groups[$advance['employee_id']][] = $advance;
        }
        $rows = [];
        foreach ($groups as $id => $advances) {
            array_push($rows, ...self::share($advances, self::deducted($db, $id)));
        }
        usort($rows, static fn (array $a, array $b): int => [$b['day'], $b['id']] <=> [$a['day'], $a['id']]);
        return $isOpenOnly ? array_values(array_filter($rows, static fn (array $row): bool => $row['left'] > 0)) : $rows;
    }

    public static function get(Db $db, int $id): array
    {
        $employee = $db->value('SELECT e.code FROM advances a JOIN employees e ON e.id = a.employee_id WHERE a.id = ?', [$id]);
        foreach ($employee === null ? [] : self::all($db, $employee) as $advance) {
            if ($advance['id'] === $id) {
                return $advance;
            }
        }
        throw new NotFoundError('Advance not found.');
    }

    /** @return list<array{month: string, status: string, advance: int}> payslips that have deducted an advance */
    public static function deductions(Db $db, int $employeeId): array
    {
        return $db->all('SELECT p.id, p.month, m.status, p.advance FROM payslips p JOIN pay_months m ON m.month = p.month '
            . 'WHERE p.employee_id = ? AND p.advance > 0 ORDER BY p.month DESC', [$employeeId]);
    }

    /** @param array{day: string, amount: int, monthly: int|null, from_month: string, reason: string} $values */
    private static function check(array $employee, array $values): void
    {
        $errors = [];
        if ($values['day'] > Clock::today()) {
            $errors[] = 'The date of the advance is in the future.';
        }
        if ($values['day'] < $employee['joined_on']) {
            $errors[] = "{$employee['name']} joined after this date.";
        }
        if ($values['from_month'] < substr($values['day'], 0, 7)) {
            $errors[] = 'An advance cannot be deducted in a month before it was given.';
        }
        if ($values['monthly'] !== null && $values['monthly'] > $values['amount']) {
            $errors[] = 'The amount per month is more than the advance.';
        }
        if ($errors) {
            throw new ValidationError($errors);
        }
    }

    public static function create(Db $db, Actor $actor, int $employeeId, array $values): int
    {
        return $db->transaction(static function () use ($db, $actor, $employeeId, $values): int {
            $employee = Employees::get($db, $employeeId);
            self::check($employee, $values);
            $id = $db->insert('advances', $values + ['employee_id' => $employeeId, 'username' => $actor->username,
                'created_at' => Clock::timestamp()]);
            Audit::record($db, $actor, 'CREATE', 'advance', $employee['code'], new: $values);
            return $id;
        });
    }

    /** Changes an advance, or deletes it (null). What final months have deducted must still be covered. */
    public static function change(Db $db, Actor $actor, int $id, ?array $values): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $values): void {
            $old = self::get($db, $id);
            if ($values !== null) {
                self::check(Employees::get($db, $old['employee_id']), $values);
            }
            $given = (int) $db->value('SELECT SUM(amount) FROM advances WHERE employee_id = ?', [$old['employee_id']]);
            $final = self::deducted($db, $old['employee_id'], '');
            if ($given - $old['amount'] + ($values['amount'] ?? 0) < $final) {
                throw new ValidationError('Final salaries have already deducted ' . Units::formatMoney($final)
                    . ' from the advances of this employee, so less than that cannot stay in the register.');
            }
            $before = array_intersect_key($old, ['day' => 1, 'amount' => 1, 'monthly' => 1, 'from_month' => 1, 'reason' => 1]);
            if ($values === null) {
                $db->run('DELETE FROM advances WHERE id = ?', [$id]);
            } else {
                $db->update('advances', $id, $values);
            }
            Audit::record($db, $actor, $values === null ? 'DELETE' : 'UPDATE', 'advance', $old['code'], $before, $values);
        });
    }
}
