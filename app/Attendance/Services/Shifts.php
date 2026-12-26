<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/** Departments, their shifts, and the plan of who works when. */
final class Shifts
{
    public const DEPARTMENT_LENGTH = 50;

    /** @return array<int, string> id => name */
    public static function departments(Db $db): array
    {
        return array_column($db->all('SELECT id, name FROM departments ORDER BY name'), 'name', 'id');
    }

    /** @return array<int, array> id => shift with its department and its length in minutes */
    public static function all(Db $db): array
    {
        $shifts = [];
        foreach ($db->all('SELECT s.*, d.name AS department FROM shifts s JOIN departments d ON d.id = s.department_id '
            . 'ORDER BY d.name, s.starts_at, s.id') as $shift) {
            $length = self::minutes($shift['ends_at']) - self::minutes($shift['starts_at']);
            $shifts[$shift['id']] = $shift + ['minutes' => $length > 0 ? $length : $length + 1440];
        }
        return $shifts;
    }

    /** "Morning 08:00–14:00" */
    public static function label(?array $shift): string
    {
        return $shift ? "{$shift['name']} {$shift['starts_at']}–{$shift['ends_at']}" : '';
    }

    public static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    public static function addDepartment(Db $db, Actor $actor, string $name): int
    {
        return $db->transaction(static function () use ($db, $actor, $name): int {
            if ($db->row('SELECT 1 FROM departments WHERE name = ?', [$name])) {
                throw new ValidationError("The department '$name' exists already.");
            }
            $id = $db->insert('departments', ['name' => $name]);
            Audit::record($db, $actor, 'CREATE', 'department', $id, new: ['name' => $name]);
            return $id;
        });
    }

    /** The id of the department with this name. A new one is added when there is none. */
    public static function departmentId(Db $db, Actor $actor, string $name): int
    {
        return $db->value('SELECT id FROM departments WHERE name = ?', [$name]) ?? self::addDepartment($db, $actor, $name);
    }

    /** @return list<array> departments with the number of their employees and shifts, sorted by name */
    public static function departmentList(Db $db): array
    {
        return $db->all('SELECT d.id, d.name, (SELECT COUNT(*) FROM employees e WHERE e.department_id = d.id '
            . 'AND (e.left_on IS NULL OR e.left_on >= ?)) AS working, (SELECT COUNT(*) FROM employees e '
            . 'WHERE e.department_id = d.id) AS employees, (SELECT COUNT(*) FROM shifts s WHERE s.department_id = d.id) AS shifts '
            . 'FROM departments d ORDER BY d.name', [Clock::today()]);
    }

    public static function renameDepartment(Db $db, Actor $actor, int $id, string $name): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $name): void {
            $old = $db->value('SELECT name FROM departments WHERE id = ?', [$id]) ?? throw new NotFoundError('Department not found.');
            if ($db->row('SELECT 1 FROM departments WHERE name = ? AND id <> ?', [$name, $id])) {
                throw new ValidationError("The department '$name' exists already.");
            }
            $db->update('departments', $id, ['name' => $name]);
            Audit::record($db, $actor, 'UPDATE', 'department', $id, ['name' => $old], ['name' => $name]);
        });
    }

    /** Removes a department that nobody has ever worked in, together with its shifts. */
    public static function deleteDepartment(Db $db, Actor $actor, int $id): void
    {
        $db->transaction(static function () use ($db, $actor, $id): void {
            $name = $db->value('SELECT name FROM departments WHERE id = ?', [$id]) ?? throw new NotFoundError('Department not found.');
            if ($db->row('SELECT 1 FROM employees WHERE department_id = ?', [$id])) {
                throw new ValidationError("There are employees in '$name'. Please move them to another department first.");
            }
            if ($db->row('SELECT 1 FROM roster WHERE shift_id IN (SELECT id FROM shifts WHERE department_id = ?)', [$id])) {
                throw new ValidationError("The shifts of '$name' are used in the roster, so it has to stay.");
            }
            $db->run('DELETE FROM shifts WHERE department_id = ?', [$id]);
            $db->run('DELETE FROM departments WHERE id = ?', [$id]);
            Audit::record($db, $actor, 'DELETE', 'department', $id, ['name' => $name]);
        });
    }

    /** Adds a shift, or changes the one with this id. */
    public static function save(Db $db, Actor $actor, ?int $id, array $values): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $values): void {
            if ($id === null) {
                if (!isset(self::departments($db)[$values['department_id']])) {
                    throw new ValidationError('Please choose a department.');
                }
                $id = $db->insert('shifts', $values);
                Audit::record($db, $actor, 'CREATE', 'shift', $id, new: $values);
                return;
            }
            $old = $db->row('SELECT * FROM shifts WHERE id = ?', [$id]) ?? throw new NotFoundError('Shift not found.');
            $db->update('shifts', $id, $values);
            Audit::record($db, $actor, 'UPDATE', 'shift', $id, array_intersect_key($old, $values), $values);
        });
    }

    /** Saves a plan: employee id => day => "", "off" or the id of a shift. Empty means the usual shift and day off. */
    public static function saveRoster(Db $db, Actor $actor, array $plan, string $from, string $to): void
    {
        Payroll::requireOpen($db, $from, $to);
        $shifts = self::all($db);
        $db->transaction(static function () use ($db, $actor, $plan, $from, $to, $shifts): void {
            foreach ($plan as $employeeId => $days) {
                Employees::get($db, (int) $employeeId);
                foreach ($days as $day => $value) {
                    if ($day < $from || $day > $to || ($value !== '' && $value !== 'off' && !isset($shifts[(int) $value]))) {
                        throw new ValidationError('The roster is not valid. Please reload the page.');
                    }
                    $db->run('DELETE FROM roster WHERE employee_id = ? AND day = ?', [(int) $employeeId, $day]);
                    if ($value !== '') {
                        $db->insert('roster', ['employee_id' => (int) $employeeId, 'day' => $day,
                            'shift_id' => $value === 'off' ? null : (int) $value]);
                    }
                }
            }
            Audit::record($db, $actor, 'UPDATE', 'roster', "$from to $to", new: ['employees' => count($plan)]);
        });
    }
}
