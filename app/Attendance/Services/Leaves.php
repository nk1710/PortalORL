<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Validation;
use MedCare\ValidationError;

/** Leave: balance, requests and approval. Days are counted in halves. */
final class Leaves
{
    public const KINDS = ['PAID' => 'Paid leave', 'UNPAID' => 'Leave without pay'];
    private const MAX_DAYS = 90;

    /** Parses days such as "7.5" or "7,5" into halves. */
    public static function parseDays(mixed $value): int
    {
        $hundredths = Validation::rate(str_replace(',', '.', Validation::string($value)));
        return $hundredths % 50 === 0 ? intdiv($hundredths, 50) : throw new BadValue('must be in half days, such as 7.5');
    }

    /** Parses a leave balance into halves. It can be below zero, such as "-2". */
    public static function parseBalance(mixed $value): int
    {
        $text = Validation::trim(Validation::string($value));
        return str_starts_with($text, '-') ? -self::parseDays(substr($text, 1)) : self::parseDays($text);
    }

    /** Approved paid leave by its dates. @return array<string, int> month => halves */
    public static function dated(Db $db, int $employeeId): array
    {
        return array_column($db->all("SELECT substr(d.day, 1, 7) AS month, SUM(d.halves) AS halves FROM leave_days d "
            . "JOIN leave_requests r ON r.id = d.request_id WHERE d.employee_id = ? AND r.kind = 'PAID' "
            . "AND r.status = 'APPROVED' GROUP BY 1", [$employeeId]), 'halves', 'month');
    }

    /**
     * Absences that the salary has paid from the balance, see available().
     *
     * @param string|null $before only those before this month, and those of final months
     * @return array<string, int> month => halves
     */
    public static function adjusted(Db $db, int $employeeId, ?string $before = null): array
    {
        return array_column($db->all('SELECT p.month, p.auto_leave AS halves FROM payslips p JOIN pay_months m '
            . 'ON m.month = p.month WHERE p.employee_id = ? AND p.auto_leave > 0 '
            . "AND (? IS NULL OR p.month < ? OR m.status = 'FINAL')", [$employeeId, $before, $before]), 'halves', 'month');
    }

    /**
     * All paid leave that was taken: with dates, without dates, and for absences.
     *
     * @param string|null $before see adjusted()
     * @return array<string, int> month => halves
     */
    public static function taken(Db $db, int $employeeId, ?string $before = null): array
    {
        $taken = self::dated($db, $employeeId);
        foreach (MonthNumbers::ofEmployee($db, $employeeId) as $month => $numbers) {
            $taken[$month] = ($taken[$month] ?? 0) + ($numbers['undated_leave'] ?? 0);
        }
        foreach (self::adjusted($db, $employeeId, $before) as $month => $halves) {
            $taken[$month] = ($taken[$month] ?? 0) + $halves;
        }
        return array_filter($taken);
    }

    /**
     * How much of an absence the balance can pay. Leave that was approved or entered for this or a later month comes
     * first, so its balance does not fall below zero.
     *
     * @param int $absent halves
     */
    public static function available(Db $db, array $employee, string $month, int $absent): int
    {
        $last = max([$month, ...array_keys(self::taken($db, $employee['id'], $month))]);
        $balances = static fn (int $halves): array => array_filter(
            self::balances($db, $employee, $last, [$month => $halves], $month),
            static fn (string $key): bool => $key >= $month, ARRAY_FILTER_USE_KEY);
        $before = $balances(0);
        for ($halves = min($absent, $before[$month] ?? 0); $halves > 0; $halves--) {
            $worse = array_filter($balances($halves),
                static fn (int $left, string $key): bool => $left < min(0, $before[$key]), ARRAY_FILTER_USE_BOTH);
            if (!$worse) {
                return $halves;
            }
        }
        return 0;
    }

    /**
     * The leave of every month until $until: what somebody has in it, and what was taken.
     *
     * Leave is added at the start of a month, the first time after the waiting period. A balance that an admin has
     * entered for a month replaces the calculated one, and the later months continue from it.
     *
     * @param array<string, int> $extra month => halves that would be taken in addition
     * @param string|null $before see adjusted()
     * @return array<string, array{has: int, taken: int}> month => halves
     */
    public static function months(Db $db, array $employee, string $until, array $extra = [], ?string $before = null): array
    {
        $settings = Settings::all($db);
        $entered = array_filter(array_column(MonthNumbers::ofEmployee($db, $employee['id']), 'leave_balance', 'month'), is_int(...));
        $taken = self::taken($db, $employee['id'], $before);
        $joined = substr($employee['joined_on'], 0, 7);
        $eligible = Month::add($joined, $settings['leave_wait_months']);
        $left = 0;
        $months = [];
        for ($month = $joined; $month <= $until; $month = Month::add($month, 1)) {
            if ((int) substr($month, 5) === $settings['leave_year_start']) {
                $left = min($left, $settings['leave_carry']);
            }
            if ($month >= $eligible) {
                $left += $settings['leave_per_month'];
                if ($month === $eligible && $settings['leave_backdated']) {
                    $left += $settings['leave_per_month'] * $settings['leave_wait_months'];
                }
            }
            $months[$month] = ['has' => $entered[$month] ?? $left, 'taken' => ($taken[$month] ?? 0) + ($extra[$month] ?? 0)];
            $left = $months[$month]['has'] - $months[$month]['taken'];
        }
        return $months;
    }

    /**
     * Balance at the end of every month until $until.
     *
     * @param array<string, int> $extra month => halves that would be taken in addition
     * @param string|null $before see adjusted()
     * @return array<string, int> month => halves
     */
    public static function balances(Db $db, array $employee, string $until, array $extra = [], ?string $before = null): array
    {
        return array_map(static fn (array $month): int => $month['has'] - $month['taken'],
            self::months($db, $employee, $until, $extra, $before));
    }

    public static function balance(Db $db, array $employee): int
    {
        $balances = self::balances($db, $employee, Month::current());
        return $balances ? end($balances) : 0;
    }

    /** Working days of a period: day => halves. */
    private static function workingDays(Db $db, int $employeeId, string $from, string $to, bool $isHalf): array
    {
        $days = [];
        foreach (Days::between($db, $from, $to, $employeeId)[$employeeId] ?? [] as $day => $result) {
            if (!$result['is_off'] && $result['holiday'] === '') {
                $days[$day] = $isHalf ? 1 : 2;
            }
        }
        return $days;
    }

    /**
     * Throws when the paid leave of these days is more than the balance. Nothing may become negative later either.
     * Leave that open months have used for absences does not count: a request comes first, and they get what is left.
     */
    private static function requireBalance(Db $db, array $employee, array $days): void
    {
        $extra = [];
        foreach ($days as $day => $halves) {
            $month = substr((string) $day, 0, 7);
            $extra[$month] = ($extra[$month] ?? 0) + $halves;
        }
        if (!$extra) {
            return;
        }
        $first = min(array_keys($extra));
        $until = max([...array_keys(self::taken($db, $employee['id'], '')), ...array_keys($extra)]);
        $affected = static fn (array $extra): array => array_filter(self::balances($db, $employee, $until, $extra, ''),
            static fn (string $month): bool => $month >= $first, ARRAY_FILTER_USE_KEY);
        $after = $affected($extra);
        if (!$after || min($after) < 0) {
            $before = $affected([]);
            $left = $before ? max(0, min($before)) : 0;
            throw new ValidationError('Only ' . days($left) . ' day(s) of paid leave are left for this time, but '
                . days(array_sum($extra)) . ' are needed. Please use "Leave without pay" for the rest.');
        }
    }

    /** Files a request. An admin can enter leave that is approved at once. */
    public static function request(Db $db, Actor $actor, int $employeeId, array $values, bool $isApproved = false): int
    {
        ['kind' => $kind, 'from_day' => $from, 'to_day' => $to, 'half_day' => $isHalf, 'reason' => $reason] = $values;
        if (!isset(self::KINDS[$kind])) {
            throw new ValidationError('Please choose the kind of leave.');
        }
        if ($to < $from) {
            throw new ValidationError('The last day is before the first day.');
        }
        if ($isHalf && $from !== $to) {
            throw new ValidationError('A half day must start and end on the same day.');
        }
        if (Clock::daysBetween($from, $to) >= self::MAX_DAYS) {
            throw new ValidationError('A request can have at most ' . self::MAX_DAYS . ' days.');
        }
        Payroll::requireOpen($db, $from, $to);
        return $db->transaction(static function () use ($db, $actor, $employeeId, $values, $isApproved, $kind, $from, $to,
                                                        $isHalf, $reason): int {
            $employee = Employees::get($db, $employeeId);
            if ($from < $employee['joined_on'] || ($employee['left_on'] !== null && $to > $employee['left_on'])) {
                throw new ValidationError('These days are outside the employment.');
            }
            $other = $db->row("SELECT * FROM leave_requests WHERE employee_id = ? AND status IN ('PENDING', 'APPROVED') "
                . 'AND from_day <= ? AND to_day >= ?', [$employeeId, $to, $from]);
            if ($other) {
                throw new ValidationError('There is already a request for ' . Clock::displayDate($other['from_day'])
                    . ' to ' . Clock::displayDate($other['to_day']) . '.');
            }
            $days = self::workingDays($db, $employeeId, $from, $to, (bool) $isHalf);
            if (!$days) {
                throw new ValidationError('These days are holidays or days off, so no leave is needed.');
            }
            if ($kind === 'PAID') {
                $pending = array_column($db->all("SELECT d.day, d.halves FROM leave_days d JOIN leave_requests r "
                    . "ON r.id = d.request_id WHERE d.employee_id = ? AND r.kind = 'PAID' AND r.status = 'PENDING'",
                    [$employeeId]), 'halves', 'day');
                self::requireBalance($db, $employee, $days + $pending);
            }
            $id = $db->insert('leave_requests', ['employee_id' => $employeeId, 'kind' => $kind, 'from_day' => $from,
                'to_day' => $to, 'half_day' => (int) $isHalf, 'reason' => $reason, 'created_at' => Clock::timestamp()]
                + ($isApproved ? ['status' => 'APPROVED', 'decided_by' => $actor->username,
                    'decided_at' => Clock::timestamp()] : []));
            foreach ($days as $day => $halves) {
                $db->insert('leave_days', ['request_id' => $id, 'employee_id' => $employeeId, 'day' => $day,
                    'halves' => $halves]);
            }
            Audit::record($db, $actor, $isApproved ? 'CREATE_APPROVED' : 'CREATE', 'leave', $id,
                new: ['employee' => $employee['code']] + $values);
            return $id;
        });
    }

    /** Id of the employee who has sent a request. */
    public static function owner(Db $db, int $id): int
    {
        return $db->value('SELECT employee_id FROM leave_requests WHERE id = ?', [$id]) ?? throw new NotFoundError('Request not found.');
    }

    /** Approves or rejects a request. An approved one can be rejected later while the month is open. */
    public static function decide(Db $db, Actor $actor, int $id, bool $approve, string $note): void
    {
        $db->transaction(static function () use ($db, $actor, $id, $approve, $note): void {
            $request = $db->row('SELECT * FROM leave_requests WHERE id = ?', [$id])
                ?? throw new NotFoundError('Request not found.');
            if ($request['status'] !== 'PENDING' && ($approve || $request['status'] !== 'APPROVED')) {
                throw new ValidationError('This request was already decided or cancelled.');
            }
            Payroll::requireOpen($db, $request['from_day'], $request['to_day']);
            if ($approve && $request['kind'] === 'PAID') {
                self::requireBalance($db, Employees::get($db, $request['employee_id']), array_column(
                    $db->all('SELECT day, halves FROM leave_days WHERE request_id = ?', [$id]), 'halves', 'day'));
            }
            $status = $approve ? 'APPROVED' : 'REJECTED';
            $db->update('leave_requests', $id, ['status' => $status, 'decided_by' => $actor->username, 'note' => $note,
                'decided_at' => Clock::timestamp()]);
            Audit::record($db, $actor, $status, 'leave', $id, ['status' => $request['status']], ['status' => $status],
                $note);
        });
    }

    /** The employee takes back a request that nobody has decided yet. */
    public static function cancel(Db $db, Actor $actor, int $employeeId, int $id): void
    {
        $db->transaction(static function () use ($db, $actor, $employeeId, $id): void {
            if (!$db->row("SELECT 1 FROM leave_requests WHERE id = ? AND employee_id = ? AND status = 'PENDING'",
                [$id, $employeeId])) {
                throw new NotFoundError('This request cannot be cancelled any more.');
            }
            $db->update('leave_requests', $id, ['status' => 'CANCELLED']);
            Audit::record($db, $actor, 'CANCEL', 'leave', $id);
        });
    }

    /** @return list<array> requests with the name of the employee and the number of days, newest first */
    public static function all(Db $db, ?int $employeeId, ?string $status, int $limit = 200, ?array $team = null): array
    {
        return $db->all('SELECT r.*, e.name, e.code, e.branch, (SELECT COALESCE(SUM(halves), 0) FROM leave_days d '
            . 'WHERE d.request_id = r.id) AS halves FROM leave_requests r JOIN employees e ON e.id = r.employee_id '
            . 'WHERE (? IS NULL OR r.employee_id = ?) AND (? IS NULL OR r.status = ?)' . Teams::condition($team, 'r.employee_id')
            . ' ORDER BY r.id DESC LIMIT ?',
            [$employeeId, $employeeId, $status, $status, $limit]);
    }
}
