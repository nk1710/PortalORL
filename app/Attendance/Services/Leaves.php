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
use MedCare\Spreadsheet\Sheet;
use MedCare\Validation;
use MedCare\ValidationError;

/** Leave: balance, requests and approval. Days are counted in halves. */
final class Leaves
{
    public const KINDS = ['PAID' => 'Paid leave', 'UNPAID' => 'Leave without pay'];
    private const MAX_DAYS = 90;

    /** Parses days such as "7.5" into halves. */
    public static function parseDays(mixed $value): int
    {
        $hundredths = Validation::rate($value);
        return $hundredths % 50 === 0 ? intdiv($hundredths, 50) : throw new BadValue('must be in half days, such as 7.5');
    }

    /**
     * Balance at the end of every month until $until.
     *
     * Leave is added at the start of a month, the first time after the waiting period.
     *
     * @param array<string, int> $extra month => halves that would be used in addition
     * @return array<string, int> month => halves
     */
    public static function balances(Db $db, array $employee, string $until, array $extra = []): array
    {
        $settings = Settings::all($db);
        $used = array_column($db->all("SELECT substr(d.day, 1, 7) AS month, SUM(d.halves) AS halves FROM leave_days d "
            . "JOIN leave_requests r ON r.id = d.request_id WHERE d.employee_id = ? AND r.kind = 'PAID' "
            . "AND r.status = 'APPROVED' GROUP BY 1", [$employee['id']]), 'halves', 'month');
        $joined = substr($employee['joined_on'], 0, 7);
        $isOpened = $employee['leave_opening'] !== null;
        $start = $isOpened ? $employee['leave_opening_month'] : $joined;
        $eligible = Month::add($joined, $settings['leave_wait_months']);
        $balance = $isOpened ? $employee['leave_opening'] : 0;
        $balances = [];
        for ($month = $start; $month <= $until; $month = Month::add($month, 1)) {
            if ($month !== $start && (int) substr($month, 5) === $settings['leave_year_start']) {
                $balance = min($balance, $settings['leave_carry']);
            }
            // The opening balance already contains the leave of its own month.
            if ($month >= $eligible && !($isOpened && $month === $start)) {
                $balance += $settings['leave_per_month'];
                if ($month === $eligible && $settings['leave_backdated']) {
                    $balance += $settings['leave_per_month'] * $settings['leave_wait_months'];
                }
            }
            $balance -= ($used[$month] ?? 0) + ($extra[$month] ?? 0);
            $balances[$month] = $balance;
        }
        return $balances;
    }

    public static function balance(Db $db, array $employee): int
    {
        $balances = self::balances($db, $employee, Month::current());
        return $balances ? end($balances) : 0;
    }

    /**
     * Sets the balance of many employees from an Excel list with the columns Employee ID and Leave balance.
     *
     * The balance contains the leave added in $month, but the leave taken in it is not subtracted yet.
     * Nothing is changed when a row has a mistake. Rows without a balance are skipped.
     */
    public static function importBalances(Db $db, Actor $actor, string $file, string $month): int
    {
        $codes = ['employeeid', 'empid', 'empcode', 'employeecode'];
        $balances = ['leavebalance', 'balance', 'balanceindays'];
        $sheet = Sheet::read($file, [...$codes, ...$balances]);
        $code = Columns::find($sheet, $codes);
        $balance = Columns::find($sheet, $balances);
        if ($code === null || $balance === null) {
            throw new ValidationError('The file needs the columns "Employee ID" and "Leave balance".');
        }
        return $db->transaction(static function () use ($db, $actor, $sheet, $code, $balance, $month): int {
            $seen = $errors = [];
            foreach ($sheet->rows as $number => $row) {
                $id = Validation::squash(Validation::string($row[$code] ?? null));
                if (Validation::string($row[$balance] ?? null) === '') {
                    continue;
                }
                try {
                    $employee = $db->row('SELECT id, joined_on FROM employees WHERE code = ?', [$id])
                        ?? throw new BadValue("has the unknown employee ID '$id'");
                    if (isset($seen[$employee['id']])) {
                        throw new BadValue("has the employee ID '$id' again");
                    }
                    if ($month < substr($employee['joined_on'], 0, 7)) {
                        throw new BadValue('is for a month before the joining date');
                    }
                    $seen[$employee['id']] = true;
                    Employees::update($db, $actor, $employee['id'],
                        ['leave_opening' => self::parseDays($row[$balance]), 'leave_opening_month' => $month]);
                } catch (BadValue $error) {
                    $errors[] = "Row $number {$error->getMessage()}.";
                }
            }
            if ($errors || !$seen) {
                throw new ValidationError([...array_slice($errors, 0, 15), 'Nothing was imported.']);
            }
            return count($seen);
        });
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

    /** Throws when the paid leave of these days is more than the balance. Nothing may become negative later either. */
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
        $lastUsed = (string) $db->value("SELECT MAX(substr(d.day, 1, 7)) FROM leave_days d JOIN leave_requests r "
            . "ON r.id = d.request_id WHERE d.employee_id = ? AND r.kind = 'PAID' AND r.status = 'APPROVED'",
            [$employee['id']]);
        $until = max($lastUsed, max(array_keys($extra)));
        $affected = static fn (array $extra): array => array_filter(self::balances($db, $employee, $until, $extra),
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
    public static function all(Db $db, ?int $employeeId, ?string $status, int $limit = 200): array
    {
        return $db->all('SELECT r.*, e.name, e.code, e.branch, (SELECT COALESCE(SUM(halves), 0) FROM leave_days d '
            . 'WHERE d.request_id = r.id) AS halves FROM leave_requests r JOIN employees e ON e.id = r.employee_id '
            . 'WHERE (? IS NULL OR r.employee_id = ?) AND (? IS NULL OR r.status = ?) ORDER BY r.id DESC LIMIT ?',
            [$employeeId, $employeeId, $status, $status, $limit]);
    }
}
