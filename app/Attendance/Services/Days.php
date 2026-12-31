<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Clock;
use MedCare\Db;

/**
 * Turns punches, roster, leave and holidays into one result per employee and day.
 *
 * A night shift belongs to the day on which it starts. Nothing of this is stored: the result
 * always follows from the data. Only payslips keep a copy.
 */
final class Days
{
    /** Short texts for the tables, and what they mean */
    public const LABELS = [
        'P' => 'Present', 'HD' => 'Half day', 'A' => 'Absent', 'MP' => 'Missing punch', 'IN' => 'Working now',
        'L' => 'Paid leave', 'HL' => 'Half day leave', 'U' => 'Leave without pay', 'H' => 'Holiday', 'WO' => 'Day off',
        'HP' => 'Worked on a holiday', 'WP' => 'Worked on a day off', 'WFH' => 'Work from home',
    ];
    /** What makes a full day. The salary sheet of the hospital counts every day with a punch. */
    public const COUNTED_BY = ['PUNCH' => 'Every day with a punch is a full day',
        'TIME' => 'The time between the punches decides'];
    public const ANY_WEEK_DAY = 7;
    /** Punches this close together are one person holding the finger twice. */
    private const SAME_PUNCH_MINUTES = 5;
    private const MAX_DUTY_MINUTES = 16 * 60;
    /** Costs for grouping punches, see duties() */
    private const LONELY_PUNCH = 720;
    private const SHIFT_CHANGE = 30;
    /** Earlier punches are read too, so that a row of nights is not cut in the middle; more of them when it is longer. */
    private const DAYS_BEFORE = 10;
    private const DAYS_BEFORE_LONG_ROW = 60;
    private const MINUTES_WITHOUT_SHIFT = 480;

    /** @return array<int, array<string, array>> employee id => day => result, sorted by name */
    public static function between(Db $db, string $from, string $to, ?int $employeeId = null): array
    {
        // Days off depend on the whole month.
        $start = Month::first(substr($from, 0, 7));
        $end = Month::last(substr($to, 0, 7));
        $settings = Settings::all($db);
        $shifts = Shifts::all($db);
        $grouped = static function (string $sql, array $params) use ($db, $employeeId): array {
            $groups = [];
            if ($employeeId !== null) {
                $sql .= ' AND employee_id = ?';
                $params[] = $employeeId;
            }
            foreach ($db->all($sql, $params) as $row) {
                $groups[$row['employee_id']][] = $row;
            }
            return $groups;
        };
        $punches = $grouped('SELECT employee_id, at FROM punches WHERE at >= ? AND at < ?',
            [Clock::addDays($start, -self::DAYS_BEFORE), Clock::addDays($end, 3)]);
        $roster = $grouped('SELECT * FROM roster WHERE day BETWEEN ? AND ?', [$start, $end]);
        $corrections = $grouped('SELECT * FROM corrections WHERE day BETWEEN ? AND ?', [$start, $end]);
        $leave = $grouped("SELECT * FROM (SELECT d.*, r.kind FROM leave_days d JOIN leave_requests r "
            . "ON r.id = d.request_id AND r.status = 'APPROVED') WHERE day BETWEEN ? AND ?", [$start, $end]);
        $holidays = Holidays::between($db, $start, $end);

        $result = [];
        $employees = $db->all('SELECT * FROM employees WHERE joined_on <= ? AND (left_on IS NULL OR left_on >= ?)'
            . ($employeeId === null ? '' : ' AND id = ?') . ' ORDER BY name COLLATE NOCASE, id',
            [$to, $from, ...($employeeId === null ? [] : [$employeeId])]);
        foreach ($employees as $employee) {
            $id = $employee['id'];
            $facts = ['duties' => [], 'leave' => [], 'holidays' => [],
                'roster' => array_column($roster[$id] ?? [], 'shift_id', 'day'),
                'corrections' => array_column($corrections[$id] ?? [], null, 'day')];
            $own = array_filter($shifts, static fn (array $shift): bool
                => $shift['department_id'] === $employee['department_id'] && $shift['active']);
            $times = self::afterBreak(array_column($punches[$id] ?? [], 'at'), $start);
            if ($times === null) {
                $all = array_column($db->all('SELECT at FROM punches WHERE employee_id = ? AND at >= ? AND at < ?',
                    [$id, Clock::addDays($start, -self::DAYS_BEFORE_LONG_ROW), Clock::addDays($end, 3)]), 'at');
                $times = self::afterBreak($all, $start) ?? $all;
            }
            foreach (self::duties($times, $own) as $duty) {
                $facts['duties'][substr($duty[0], 0, 10)][] = $duty;
            }
            foreach ($leave[$id] ?? [] as $row) {
                $facts['leave'][$row['day']][$row['kind']] = $row['halves'];
            }
            foreach ($holidays as $holiday) {
                if ($holiday['branch'] === '' || $holiday['branch'] === $employee['branch']) {
                    $facts['holidays'][$holiday['day']] = $holiday['name'];
                }
            }
            $days = [];
            for ($month = substr($start, 0, 7); $month <= substr($end, 0, 7); $month = Month::add($month, 1)) {
                $count = self::monthlyOffs($employee, $month);
                $facts['off'] = self::plannedOffs($employee, $month, $facts, $count);
                $own = [];
                for ($day = Month::first($month); $day <= Month::last($month); $day = Clock::addDays($day, 1)) {
                    $own[$day] = self::day($employee, $day, $facts, $shifts, $settings);
                }
                $days += self::daysOff($own, $count);
            }
            $result[$id] = array_filter($days, static fn (string $day): bool => $day >= $from && $day <= $to,
                ARRAY_FILTER_USE_KEY);
        }
        return $result;
    }

    /**
     * Leaves out the punches before the first long break, because their duty may have started even earlier.
     * Returns null when there are punches before the start, but no break.
     */
    private static function afterBreak(array $punches, string $start): ?array
    {
        sort($punches);
        foreach ($punches as $index => $punch) {
            if ($index && strtotime($punch) - strtotime($punches[$index - 1]) > self::MAX_DUTY_MINUTES * 60) {
                return array_slice($punches, $index);
            }
            if ($punch >= $start) {
                return $index ? null : $punches;
            }
        }
        return $punches;
    }

    /**
     * Groups punches into duties.
     *
     * The machine does not know whether a punch is "in" or "out". Counting in pairs would turn all
     * following nights into days after one forgotten punch. Therefore the grouping that fits the
     * shifts of the department best is used: it has the fewest lonely punches, times near the start
     * and end of a shift, and few changes between shifts.
     *
     * @param list<string> $punches
     * @param list<array> $shifts shifts of the department
     * @return list<array{string, string, int}> first punch, last punch, number of punches
     */
    public static function duties(array $punches, array $shifts): array
    {
        sort($punches);
        $times = $texts = [];
        foreach ($punches as $punch) {
            $minute = intdiv(strtotime($punch), 60);
            if (!$times || $minute - end($times) >= self::SAME_PUNCH_MINUTES) {
                $times[] = $minute;
                $texts[] = $punch;
            }
        }
        $count = count($times);
        $shifts = array_map(static fn (array $shift): array => [Shifts::minutes($shift['starts_at']), $shift['minutes']],
            array_values($shifts));
        $shifts = [...$shifts, ...self::doubleShifts($shifts)];
        // $best[punch][shift of the duty before] = [costs, punch and shift of the step before]
        $best = array_fill(0, $count + 1, []);
        $best[0][-1] = [0, null, null];
        for ($from = 0; $from < $count; $from++) {
            foreach ($best[$from] as $previous => [$cost]) {
                for ($to = $from; $to < $count && $times[$to] - $times[$from] <= self::MAX_DUTY_MINUTES; $to++) {
                    foreach (self::dutyCosts($times[$from], $times[$to], $shifts, $previous) as $shift => $more) {
                        // With equal costs the lonely punch is the last one: people start with an "in".
                        $sum = $cost + $more + ($from === $to ? ($count - $from) / 1000 : 0);
                        if (!isset($best[$to + 1][$shift]) || $sum < $best[$to + 1][$shift][0]) {
                            $best[$to + 1][$shift] = [$sum, $from, $previous];
                        }
                    }
                }
            }
        }
        $duties = [];
        $position = $count;
        $shift = null;
        foreach ($best[$count] as $key => $step) {
            $shift = $shift === null || $step[0] < $best[$count][$shift][0] ? $key : $shift;
        }
        while ($position > 0) {
            [, $from, $previous] = $best[$position][$shift];
            array_unshift($duties, [$texts[$from], $texts[$position - 1], $position - $from]);
            [$position, $shift] = [$from, $previous];
        }
        return $duties;
    }

    /**
     * Two shifts in a row that one person can work, such as 08:00 to 20:00 for morning and evening.
     * Without them, a row of such days would look like nights, because only a night is as long.
     *
     * @param list<array{int, int}> $shifts start and length in minutes
     * @return list<array{int, int}>
     */
    private static function doubleShifts(array $shifts): array
    {
        $double = [];
        foreach ($shifts as [$start, $length]) {
            foreach ($shifts as [$nextStart, $nextLength]) {
                $gap = ($nextStart - $start + 1440) % 1440;
                $total = $gap + $nextLength;
                if ($gap > 0 && $gap <= $length && $total > $length && $total <= self::MAX_DUTY_MINUTES) {
                    $double[] = [$start, $total];
                }
            }
        }
        return $double;
    }

    /**
     * How badly two punches fit each shift, in minutes.
     *
     * @param list<array{int, int}> $shifts start and length in minutes
     * @return array<int, int> index of the shift => costs
     */
    private static function dutyCosts(int $in, int $out, array $shifts, int $previous): array
    {
        if ($in === $out) {
            return [$previous => self::LONELY_PUNCH];
        }
        if (!$shifts) {
            return [-1 => abs($out - $in - self::MINUTES_WITHOUT_SHIFT)];
        }
        $clock = Shifts::minutes(date('H:i', $in * 60));
        $costs = [];
        foreach ($shifts as $index => [$start, $length]) {
            $late = ($clock - $start + 2160) % 1440 - 720; // between -720 and 719
            $costs[$index] = abs($late) + abs($out - $in + $late - $length)
                + ($previous >= 0 && $previous !== $index ? self::SHIFT_CHANGE : 0);
        }
        return $costs;
    }

    private static function day(array $employee, string $day, array $facts, array $shifts, array $settings): array
    {
        $result = ['status' => '', 'paid' => 0, 'worked' => 0, 'leave' => 0, 'unpaid_leave' => 0, 'in' => null, 'out' => null,
            'minutes' => 0, 'late' => 0, 'early' => 0, 'extra' => 0, 'short' => 0, 'extra_halves' => 0, 'shift' => null,
            'holiday' => $facts['holidays'][$day] ?? '', 'is_off' => false,
            'correction' => $facts['corrections'][$day] ?? null];
        if ($day < $employee['joined_on'] || ($employee['left_on'] !== null && $day > $employee['left_on'])) {
            return $result;
        }
        $result['is_off'] = isset($facts['off'][$day]);
        $result['shift'] = $shifts[$facts['roster'][$day] ?? $employee['shift_id'] ?? 0] ?? null;
        $correction = $result['correction'];
        $fixedStatus = $correction && $correction['status'] !== 'TIMES' ? $correction['status'] : '';

        $duties = $facts['duties'][$day] ?? [];
        if ($correction && $fixedStatus === '') {
            $isNextDay = $correction['out_time'] <= $correction['in_time'];
            $duties = [["$day {$correction['in_time']}",
                ($isNextDay ? Clock::addDays($day, 1) : $day) . " {$correction['out_time']}", 2]];
        }
        $leave = $facts['leave'][$day] ?? [];
        if ($duties) {
            $result = self::measure($result, $duties, $employee, $shifts, $settings);
            if ($settings['count_days'] === 'PUNCH') {
                // Who has taken half of the day as leave has worked the other half.
                $result['worked'] = in_array(1, $leave, true) ? 1 : 2;
            }
        }
        $isMissing = $duties && $result['minutes'] === 0;
        if ($fixedStatus !== '') {
            $result = ['worked' => ['P' => 2, 'HD' => 1, 'WFH' => 2][$fixedStatus] ?? 0, 'late' => 0, 'early' => 0] + $result;
            $isMissing = false;
            if ($fixedStatus === 'A' || $fixedStatus === 'WO') {
                return ['status' => $fixedStatus, 'paid' => $fixedStatus === 'WO' ? 2 : 0] + $result;
            }
            if ($fixedStatus === 'WFH') {
                // A full working day done from home: paid like Present, no punch needed.
                return ['status' => 'WFH', 'paid' => 2] + $result;
            }
        }

        if ($result['is_off'] || $result['holiday'] !== '') {
            // The day is paid anyway. Work on it can be paid in addition.
            $status = $result['holiday'] !== '' ? ['H', 'HP'] : ['WO', 'WP'];
            return ['status' => $status[$result['worked'] ? 1 : 0], 'paid' => 2, 'extra_halves' => $result['worked'],
                'late' => 0, 'early' => 0] + $result;
        }
        $result['leave'] = min($leave['PAID'] ?? 0, 2 - $result['worked']);
        $result['paid'] = $result['worked'] + $result['leave'];
        $result['unpaid_leave'] = min($leave['UNPAID'] ?? 0, 2 - $result['paid']);
        $today = Clock::today();
        if (!$duties && !$leave && !$correction && $day >= $today) {
            return $result; // nothing is known yet
        }
        // Until the shift must be over, a short time only means that the person is still at work.
        $length = self::fullDay($employee, $result['shift']);
        $isRunning = !$correction && $duties && $result['minutes'] * 100 < $length * $settings['full_day_percent']
            && time() - strtotime($result['in']) < ($length + 240) * 60;
        $result['status'] = match (true) {
            $isRunning => 'IN',
            // The forgotten punch stays visible, also when the day counts.
            $isMissing && $result['worked'] === 2 => 'MP',
            $result['worked'] === 2 => 'P',
            $result['leave'] === 2 => 'L',
            $result['leave'] === 1 => 'HL',
            $isMissing => 'MP',
            $result['worked'] === 1 => 'HD',
            isset($leave['UNPAID']) => 'U',
            default => 'A',
        };
        // Less time than the shift, or than the half of it that is no leave. The minutes that somebody may be late are free.
        // A day that counts as absent is marked as absent only.
        if ($result['minutes'] && $result['worked'] && $fixedStatus === '' && !$isRunning && time() - strtotime($result['in']) >= $length * 60) {
            $missing = intdiv($length * max(0, 2 - array_sum($leave)), 2) - $result['minutes'];
            $result['short'] = $missing > $settings['grace_minutes'] ? $missing : 0;
        }
        return $isRunning ? ['early' => 0] + $result : $result;
    }

    /** Minutes of a full day: those agreed with somebody who works part time, or those of the shift. */
    private static function fullDay(array $employee, ?array $shift): int
    {
        return ($employee['employment'] === 'PART' ? $employee['daily_minutes'] : null)
            ?? $shift['minutes'] ?? self::MINUTES_WITHOUT_SHIFT;
    }

    /** Compares the duties of a day with its shift. */
    private static function measure(array $result, array $duties, array $employee, array $shifts, array $settings): array
    {
        $result['in'] = $duties[0][0];
        $day = substr($result['in'], 0, 10);
        [, $last, $count] = $duties[count($duties) - 1];
        $result['out'] = $count > 1 ? $last : null;
        foreach ($duties as [$first, $last]) {
            $result['minutes'] += intdiv(strtotime($last) - strtotime($first), 60);
        }
        $shift = $result['shift'] ??= self::nearestShift($shifts, $employee['department_id'], substr($result['in'], 11));
        $length = self::fullDay($employee, $shift);
        $result['worked'] = match (true) {
            $result['minutes'] === 0 => 0,
            $result['minutes'] * 100 >= $length * $settings['full_day_percent'] => 2,
            $result['minutes'] * 100 >= $length * $settings['half_day_percent'] => 1,
            default => 0,
        };
        $result['extra'] = max(0, $result['minutes'] - $length);
        // Nobody is late for a shift that is not the agreed time of a part-time job.
        if ($shift && $shift['minutes'] === $length) {
            $begin = strtotime("$day {$shift['starts_at']}");
            $late = intdiv(strtotime($result['in']) - $begin, 60);
            $result['late'] = $late > $settings['grace_minutes'] ? $late : 0;
            if ($count > 1 && count($duties) === 1) {
                $result['early'] = max(0, intdiv($begin + $length * 60 - strtotime($result['out']), 60));
            }
        }
        return $result;
    }

    /** The shift of the department that starts closest to this time. */
    private static function nearestShift(array $shifts, int $departmentId, string $time): ?array
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($shifts as $shift) {
            if ($shift['department_id'] !== $departmentId || !$shift['active']) {
                continue;
            }
            $distance = abs(Shifts::minutes($time) - Shifts::minutes($shift['starts_at']));
            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$shift, $distance];
            }
        }
        return $best;
    }

    /**
     * How many days off somebody has in a month: the number of the employee, or as many as the month has Sundays.
     * Somebody who joins or leaves during the month gets the Sundays, or the share of the number, of that time.
     */
    public static function monthlyOffs(array $employee, string $month): int
    {
        $from = max(Month::first($month), $employee['joined_on']);
        $to = min(Month::last($month), $employee['left_on'] ?? Month::last($month));
        $employed = $sundays = 0;
        for ($day = $from; $day <= $to; $day = Clock::addDays($day, 1)) {
            $employed++;
            $sundays += self::weekDay($day) === 0 ? 1 : 0;
        }
        return $employee['monthly_offs'] === null ? $sundays
            : (int) round($employee['monthly_offs'] * $employed / Month::days($month));
    }

    private static function weekDay(string $day): int
    {
        return (int) (new \DateTimeImmutable($day))->format('w');
    }

    /**
     * The planned days off of a month, from the roster and the fixed day of the week, but not more than $count.
     * A holiday is paid anyway, so it does not use up a day off. Those that an admin has entered do.
     *
     * @return array<string, true>
     */
    private static function plannedOffs(array $employee, string $month, array $facts, int $count): array
    {
        $planned = [];
        for ($day = Month::first($month); $day <= Month::last($month); $day = Clock::addDays($day, 1)) {
            if ($day < $employee['joined_on'] || ($employee['left_on'] !== null && $day > $employee['left_on'])) {
                continue;
            }
            $entered = $facts['corrections'][$day]['status'] ?? '';
            $isOff = array_key_exists($day, $facts['roster']) ? $facts['roster'][$day] === null
                : self::weekDay($day) === $employee['week_off'];
            if ($entered === 'WO') {
                $count--;
            } elseif ($isOff && $entered !== 'A' && !isset($facts['holidays'][$day])) {
                $planned[$day] = true;
            }
        }
        return array_slice($planned, 0, max(0, $count), true);
    }

    /**
     * Days off that were not planned are the first absences of the month.
     * Somebody who was absent all the time does not get a day off paid.
     */
    private static function daysOff(array $month, int $count): array
    {
        $absent = array_keys(array_filter($month, static fn (array $day): bool => $day['status'] === 'A' && !$day['correction']));
        if (array_filter($month, self::isAttendance(...))) {
            $used = count(array_filter($month, static fn (array $day): bool => in_array($day['status'], ['WO', 'WP'], true)));
            foreach (array_slice($absent, 0, max(0, $count - $used)) as $day) {
                $month[$day] = ['status' => 'WO', 'paid' => 2] + $month[$day];
            }
        } elseif ($absent) {
            foreach ($month as $day => $result) {
                if ($result['status'] === 'WO' && $day < Clock::today()) {
                    $month[$day] = ['status' => 'A', 'paid' => 0] + $result;
                }
            }
        }
        return $month;
    }

    /** Adds up the days of one employee. All days are in halves, times in minutes. */
    public static function totals(array $days, array $settings): array
    {
        $total = ['worked' => 0, 'paid' => 0, 'leave' => 0, 'absent' => 0, 'off' => 0, 'holidays' => 0,
            'extra_halves' => 0, 'lates' => 0, 'minutes' => 0, 'extra' => 0, 'short' => 0, 'shorts' => 0, 'missing' => 0,
            'late_cut' => 0];
        foreach ($days as $day) {
            foreach (['worked', 'paid', 'leave', 'extra_halves', 'minutes', 'extra', 'short'] as $key) {
                $total[$key] += $day[$key];
            }
            $total['lates'] += $day['late'] > 0 ? 1 : 0;
            $total['shorts'] += $day['short'] > 0 ? 1 : 0;
            $total['missing'] += $day['status'] === 'MP' ? 1 : 0;
            $total['off'] += in_array($day['status'], ['WO', 'WP'], true) ? 2 : 0;
            $total['holidays'] += in_array($day['status'], ['H', 'HP'], true) ? 2 : 0;
            $total['absent'] += in_array($day['status'], ['', 'IN'], true) ? 0 : 2 - $day['paid'];
        }
        if ($settings['lates_per_half_day'] > 0) {
            $total['late_cut'] = min($total['paid'], intdiv($total['lates'], $settings['lates_per_half_day']));
            $total['paid'] -= $total['late_cut'];
        }
        return $total;
    }

    /**
     * Pays absences from the leave balance.
     *
     * @param array $total result of monthTotals()
     */
    public static function payFromLeave(array $total, int $halves): array
    {
        $halves = max(0, min($halves, $total['coverable']));
        return array_replace($total, ['leave' => $total['leave'] + $halves, 'paid' => $total['paid'] + $halves,
            'absent' => $total['absent'] - $halves, 'auto_leave' => $halves]);
    }

    /**
     * How long somebody was at work on the days of the last two months that have an in and an out time.
     *
     * @return array{int, int} number of days, and their average in minutes
     */
    public static function usualMinutes(Db $db, int $employeeId): array
    {
        $days = self::between($db, Clock::addDays(Clock::today(), -60), Clock::addDays(Clock::today(), -1), $employeeId);
        $minutes = array_filter(array_column($days[$employeeId] ?? [], 'minutes'));
        return [count($minutes), $minutes ? intdiv(array_sum($minutes), count($minutes)) : 0];
    }

    /**
     * Adds up a month of many employees, with the days off, the holidays and the leave that an admin has entered as numbers.
     * Without an entered number, everybody who came has the monthly days off of the employee.
     *
     * The paid days are the sum of worked days, days off, holidays and leave, but not more than the days of the month.
     * That is how the salary sheet of the hospital counts: work on a day off or a holiday replaces an absence.
     *
     * @param array<int, array<string, array>> $days result of between() for the whole month
     * Absences that the salary has paid from the leave balance are leave too.
     *
     * @return array<int, array> employee id => totals; "counted_off" and "counted_holidays" are those in the list of
     *     days, "coverable" are the absences that leave could pay, and "has_attendance" is false for somebody who has no
     *     punch, no leave and no entry of an admin in the month
     */
    public static function monthTotals(Db $db, string $month, array $days, array $settings): array
    {
        $numbers = MonthNumbers::ofMonth($db, $month);
        $employees = array_column($db->all('SELECT id, joined_on, left_on, monthly_offs FROM employees'), null, 'id');
        $adjusted = array_column($db->all('SELECT employee_id, auto_leave FROM payslips WHERE month = ? AND auto_leave > 0', [$month]),
            'auto_leave', 'employee_id');
        $totals = [];
        foreach ($days as $id => $own) {
            $total = self::totals($own, $settings);
            $off = $numbers[$id]['days_off'] ?? null;
            $leave = $numbers[$id]['undated_leave'] ?? 0;
            $came = array_filter($own, self::isAttendance(...)) !== [];
            $holidays = $numbers[$id]['holidays'] ?? null;
            $total += ['counted_off' => $total['off'], 'entered_off' => $off, 'counted_holidays' => $total['holidays'],
                'entered_holidays' => $holidays, 'entered_leave' => $numbers[$id]['undated_leave'] ?? null,
                'has_attendance' => $leave > 0 || $came];
            $total['holidays'] = $holidays ?? $total['holidays'];
            $total['off'] = $off ?? ($came
                ? max($total['off'], 2 * self::monthlyOffs($employees[$id], $month)) : $total['off']);
            $total['leave'] += $leave;
            $before = $total['paid'] + $total['late_cut'];
            $limit = 2 * count(array_filter($own, static fn (array $day): bool => $day['status'] !== ''));
            $sum = $total['worked'] + $total['off'] + $total['holidays'] + $total['leave'];
            $paid = min($sum, $limit);
            $total['extra_halves'] = min($total['extra_halves'], $sum - $paid);
            $total['absent'] = max(0, $total['absent'] + $before - $paid);
            $total['late_cut'] = min($total['late_cut'], $paid);
            $total['paid'] = $paid - $total['late_cut'];
            // Leave without pay was asked for like this, and a missing punch waits for its correction.
            $total['coverable'] = max(0, $total['absent'] - array_sum(array_map(static fn (array $day): int
                => $day['status'] === 'MP' ? 2 - $day['paid'] : $day['unpaid_leave'], $own)));
            $totals[$id] = self::payFromLeave($total, $adjusted[$id] ?? 0);
        }
        return $totals;
    }

    /** Whether somebody came, had leave, or got a correction on this day. Being marked absent is not attendance. */
    private static function isAttendance(array $day): bool
    {
        return $day['in'] !== null || $day['worked'] || $day['leave'] || ($day['correction']['status'] ?? 'A') !== 'A';
    }
}
