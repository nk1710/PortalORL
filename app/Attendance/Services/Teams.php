<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/**
 * Supervisors and their teams. A supervisor decides about everybody below, also about the teams of the supervisors
 * in the own team. Nobody is in the own team, so nobody decides about own requests.
 */
final class Teams
{
    /** Ids of everybody below a supervisor who still works here. @return list<int> */
    public static function members(Db $db, int $supervisorId): array
    {
        return array_column($db->all('WITH RECURSIVE team (id) AS (SELECT id FROM employees WHERE supervisor_id = ? '
            . 'UNION SELECT e.id FROM employees e JOIN team t ON e.supervisor_id = t.id) '
            . 'SELECT e.id FROM employees e JOIN team t ON t.id = e.id WHERE e.id <> ? AND (e.left_on IS NULL OR e.left_on >= ?) '
            . 'ORDER BY e.name COLLATE NOCASE, e.id', [$supervisorId, $supervisorId, Clock::today()]), 'id');
    }

    /**
     * The part of a query that keeps only the rows of a team.
     *
     * @param list<int>|null $team null is everybody
     */
    public static function condition(?array $team, string $column): string
    {
        return $team === null ? '' : " AND $column IN (" . implode(', ', array_map(intval(...), $team) ?: [0]) . ')';
    }

    /** Requests and remote punches that wait for a decision. @return array{requests: int, punches: int} */
    public static function waiting(Db $db, ?array $team): array
    {
        $count = static fn (string $table): int => (int) $db->value("SELECT COUNT(*) FROM $table WHERE status = 'PENDING'"
            . self::condition($team, 'employee_id'));
        return ['requests' => $count('leave_requests') + $count('regularizations'), 'punches' => $count('mobile_punches')];
    }

    /** Who decides about an employee, for messages: the name of the supervisor, or "the admin". */
    public static function decider(Db $db, array $employee): string
    {
        return $db->value('SELECT name FROM employees WHERE id = ? AND (left_on IS NULL OR left_on >= ?)',
            [$employee['supervisor_id'], Clock::today()]) ?? 'the admin';
    }

    /** Number of working employees about whom only an admin decides. */
    public static function without(Db $db): int
    {
        $today = Clock::today();
        return (int) $db->value('SELECT COUNT(*) FROM employees e LEFT JOIN employees s ON s.id = e.supervisor_id '
            . 'AND (s.left_on IS NULL OR s.left_on >= ?) WHERE s.id IS NULL AND (e.left_on IS NULL OR e.left_on >= ?)', [$today, $today]);
    }

    /** Throws when somebody would be the own supervisor, directly or through others. */
    public static function check(Db $db, ?int $employeeId, ?int $supervisorId): void
    {
        $seen = [];
        for ($id = $supervisorId; $id !== null && !isset($seen[$id]); $id = $above['supervisor_id']) {
            $seen[$id] = true;
            $above = $db->row('SELECT name, supervisor_id FROM employees WHERE id = ?', [$id])
                ?? throw new ValidationError('This supervisor does not exist.');
            if ($id === $employeeId) {
                throw new ValidationError($id === $supervisorId ? "{$above['name']} cannot be the own supervisor."
                    : "{$above['name']} is above this supervisor already, so it cannot also be the other way round.");
            }
        }
    }

    /**
     * Sets the supervisors of several employees.
     *
     * @param array<int, int|null> $supervisors id of the employee => id of the supervisor
     * @return int number of employees whose supervisor has changed
     */
    public static function save(Db $db, Actor $actor, array $supervisors): int
    {
        return $db->transaction(static function () use ($db, $actor, $supervisors): int {
            $old = array_column($db->all('SELECT id, code, name, supervisor_id FROM employees'), null, 'id');
            $changed = array_filter($supervisors, static fn (?int $supervisor, int $id): bool
                => isset($old[$id]) && $old[$id]['supervisor_id'] !== $supervisor, ARRAY_FILTER_USE_BOTH);
            // All old ones go first, so that two people can change places.
            foreach (array_keys($changed) as $id) {
                $db->update('employees', $id, ['supervisor_id' => null]);
            }
            $name = static fn (?int $id): ?string => $id === null ? null : "{$old[$id]['name']} ({$old[$id]['code']})";
            foreach ($changed as $id => $supervisor) {
                self::check($db, $id, $supervisor);
                $db->update('employees', $id, ['supervisor_id' => $supervisor]);
                Audit::record($db, $actor, 'UPDATE', 'supervisor', $old[$id]['code'],
                    ['supervisor' => $name($old[$id]['supervisor_id'])], ['supervisor' => $name($supervisor)]);
            }
            return count($changed);
        });
    }
}
