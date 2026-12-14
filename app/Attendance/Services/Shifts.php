<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/** Departments, their shifts, and the plan of who works when. */
final class Shifts
{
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
