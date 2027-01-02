<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/** Changes to the attendance of a day: requests of employees, and entries of an admin. */
final class Corrections
{
    public const STATUSES = ['TIMES' => 'Correct the times', 'P' => 'Present', 'WFH' => 'Work from home',
        'HD' => 'Half day', 'A' => 'Absent', 'WO' => 'Day off', '' => 'Remove the correction'];

    private static function requireDay(Db $db, array $employee, string $day): void
    {
        if ($day > Clock::today()) {
            throw new ValidationError('This day is in the future.');
        }
        if ($day < $employee['joined_on'] || ($employee['left_on'] !== null && $day > $employee['left_on'])) {
            throw new ValidationError('This day is outside the employment.');
        }
        Payroll::requireOpen($db, $day, $day);
    }

    public static function request(Db $db, Actor $actor, int $employeeId, string $day, string $in, string $out,
                                   string $reason): void
    {
        $db->transaction(static function () use ($db, $actor, $employeeId, $day, $in, $out, $reason): void {
            self::requireDay($db, Employees::get($db, $employeeId), $day);
            if ($in === $out) {
                throw new ValidationError('The two times must be different.');
            }
            if ($db->row("SELECT 1 FROM regularizations WHERE employee_id = ? AND day = ? AND status = 'PENDING'",
                [$employeeId, $day])) {
                throw new ValidationError('There is already an open request for this day.');
            }
            $id = $db->insert('regularizations', ['employee_id' => $employeeId, 'day' => $day, 'in_time' => $in,
                'out_time' => $out, 'reason' => $reason, 'created_at' => Clock::timestamp()]);
            Audit::record($db, $actor, 'CREATE', 'regularization', $id, new: ['day' => $day, 'in' => $in, 'out' => $out]);
        });
    }

    /** Id of the employee who has sent a request. */
    public static function owner(Db $db, int $id): int
    {
        return $db->value('SELECT employee_id FROM regularizations WHERE id = ?', [$id]) ?? throw new NotFoundError('Request not found.');
    }

    public static function decide(Db $db, Actor $actor, int $id, bool $approve, string $note): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $approve, $note): void {
            $request = $db->row("SELECT * FROM regularizations WHERE id = ? AND status = 'PENDING'", [$id])
                ?? throw new NotFoundError('This request was already decided or cancelled.');
            if ($approve) {
                self::set($db, $actor, $request['employee_id'], $request['day'], 'TIMES', $request['in_time'],
                    $request['out_time'], "Request: {$request['reason']}");
            }
            $status = $approve ? 'APPROVED' : 'REJECTED';
            $db->update('regularizations', $id, ['status' => $status, 'decided_by' => $actor->username, 'note' => $note,
                'decided_at' => Clock::timestamp()]);
            Audit::record($db, $actor, $status, 'regularization', $id, reason: $note);
        });
    }

    public static function cancel(Db $db, Actor $actor, int $employeeId, int $id): void
    {
        $db->transaction(static function () use ($db, $actor, $employeeId, $id): void {
            if (!$db->row("SELECT 1 FROM regularizations WHERE id = ? AND employee_id = ? AND status = 'PENDING'",
                [$id, $employeeId])) {
                throw new NotFoundError('This request cannot be cancelled any more.');
            }
            $db->update('regularizations', $id, ['status' => 'CANCELLED']);
            Audit::record($db, $actor, 'CANCEL', 'regularization', $id);
        });
    }

    /** Sets what counts for a day. An empty status removes the correction, so the punches count again. */
    public static function set(Db $db, Actor $actor, int $employeeId, string $day, string $status, ?string $in,
                               ?string $out, string $reason): void
    {
        if (!isset(self::STATUSES[$status])) {
            throw new ValidationError('Please choose what counts for this day.');
        }
        if ($status === 'TIMES' && ($in === null || $out === null || $in === $out)) {
            throw new ValidationError('Please enter two different times.');
        }
        $db->transaction(static function () use ($db, $actor, $employeeId, $day, $status, $in, $out, $reason): void {
            $employee = Employees::get($db, $employeeId);
            self::requireDay($db, $employee, $day);
            $old = $db->row('SELECT status, in_time, out_time, reason FROM corrections WHERE employee_id = ? AND day = ?',
                [$employeeId, $day]);
            $db->run('DELETE FROM corrections WHERE employee_id = ? AND day = ?', [$employeeId, $day]);
            $new = ['status' => $status, 'in_time' => $status === 'TIMES' ? $in : null,
                'out_time' => $status === 'TIMES' ? $out : null];
            if ($status !== '') {
                $db->insert('corrections', $new + ['employee_id' => $employeeId, 'day' => $day, 'reason' => $reason,
                    'username' => $actor->username, 'created_at' => Clock::timestamp()]);
            }
            Audit::record($db, $actor, 'CORRECT', 'attendance', "{$employee['code']} $day", $old, $new, $reason);
        });
    }

    /** Statuses of days that "Work from home" for a whole month replaces. An empty one is today without a punch. */
    private const NOT_FULL = ['A', 'MP', 'HD', ''];

    /**
     * Marks all days of a month until today as "Work from home", and returns their number.
     *
     * Days off, holidays, leave, full days at work and days that were corrected before stay as they are.
     */
    public static function setHomeMonth(Db $db, Actor $actor, int $employeeId, string $month): int
    {
        return $db->transaction(static function () use ($db, $actor, $employeeId, $month): int {
            Payroll::requireOpen($db, Month::first($month), Month::last($month));
            $employee = Employees::get($db, $employeeId);
            $last = min(Month::last($month), Clock::today(), $employee['left_on'] ?? Clock::today());
            $count = 0;
            foreach (Days::between($db, Month::first($month), Month::last($month), $employeeId)[$employeeId] ?? [] as $day => $result) {
                if ($day >= $employee['joined_on'] && $day <= $last && !$result['is_off'] && $result['holiday'] === ''
                        && !$result['correction'] && !$result['leave'] && in_array($result['status'], self::NOT_FULL, true)) {
                    self::set($db, $actor, $employeeId, $day, 'WFH', null, null, 'Work from home for the whole month');
                    $count++;
                }
            }
            return $count;
        });
    }

    /** Removes "Work from home" from all days of a month, so the punches count again. */
    public static function removeHomeMonth(Db $db, Actor $actor, int $employeeId, string $month): int
    {
        return $db->transaction(static function () use ($db, $actor, $employeeId, $month): int {
            Payroll::requireOpen($db, Month::first($month), Month::last($month));
            $days = $db->all("SELECT day FROM corrections WHERE employee_id = ? AND status = 'WFH' AND day BETWEEN ? AND ?",
                [$employeeId, Month::first($month), Month::last($month)]);
            foreach ($days as ['day' => $day]) {
                self::set($db, $actor, $employeeId, $day, '', null, null, 'Work from home of the month removed');
            }
            return count($days);
        });
    }

    /** @return list<array> requests with the name of the employee, newest first */
    public static function all(Db $db, ?int $employeeId, ?string $status, int $limit = 200, ?array $team = null): array
    {
        return $db->all('SELECT r.*, e.name, e.code, e.branch FROM regularizations r JOIN employees e ON e.id = r.employee_id '
            . 'WHERE (? IS NULL OR r.employee_id = ?) AND (? IS NULL OR r.status = ?)' . Teams::condition($team, 'r.employee_id')
            . ' ORDER BY r.id DESC LIMIT ?',
            [$employeeId, $employeeId, $status, $status, $limit]);
    }
}
