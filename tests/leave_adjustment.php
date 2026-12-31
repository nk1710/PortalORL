<?php
/** Absences that use up leave, holidays of one employee, and part time. Loaded by run.php; it needs nothing from the other files. */
declare(strict_types=1);

use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Holidays;
use Attendance\Services\LeaveRegister;
use Attendance\Services\Leaves;
use Attendance\Services\MonthNumbers;
use Attendance\Services\Payroll;
use Attendance\Services\SalaryImport;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Store as AttendanceStore;
use MedCare\Actor;
use MedCare\BadValue;
use MedCare\ValidationError;

(static function () use ($check, $error, $folder): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');
    Settings::save($db, $hr, ['count_days' => 'PUNCH', 'leave_adjusts' => 1, 'leave_adjusts_from' => '2026-05', 'leave_per_month' => 3,
        'leave_wait_months' => 6, 'leave_backdated' => 0, 'leave_year_start' => 1, 'leave_carry' => 0]);
    $db->run("DELETE FROM holidays WHERE day BETWEEN '2026-05-01' AND '2026-07-31'"); // of the other files
    $department = array_flip(Shifts::departments($db))['HR'];
    $create = static fn (string $code, string $joined = '2025-01-10'): int => Employees::create($db, $hr, ['code' => $code,
        'name' => "Person $code", 'department_id' => $department, 'joined_on' => $joined, 'week_off' => 0], 3_100_000, null);
    // May 2026 has 31 days and 5 Sundays. Everybody comes on the other days, except on the given ones.
    $work = static function (int $id, string $month, int ...$absent) use ($db, $hr): void {
        for ($day = 1; $day <= (int) date('t', strtotime("$month-01")); $day++) {
            $date = sprintf('%s-%02d', $month, $day);
            if (date('w', strtotime($date)) !== '0' && !in_array($day, $absent, true)) {
                Corrections::set($db, $hr, $id, $date, 'P', null, null, 'Test');
            }
        }
    };
    [$some, $little, $new, $unpaid, $typed] = [$create('L1'), $create('L2'), $create('L3', '2026-03-01'), $create('L4'), $create('L5')];
    $work($some, '2026-05', 4, 5, 6, 7);
    $work($little, '2026-05', 4, 5, 6, 7);
    $work($new, '2026-05', 4);
    $work($unpaid, '2026-05', 4, 5);
    $work($typed, '2026-05', 4, 5);
    MonthNumbers::set($db, $hr, $little, '2026-05', ['leave_balance' => 3]);
    Leaves::request($db, $hr, $unpaid, ['kind' => 'UNPAID', 'from_day' => '2026-05-05', 'to_day' => '2026-05-05', 'half_day' => false,
        'reason' => 'Test'], true);
    $slip = static fn (int $id, string $month = '2026-05'): array => array_column(Payroll::slips($db, $month), null, 'employee_id')[$id];
    $days = static function (int $id, string $month = '2026-05') use ($slip): array {
        $own = $slip($id, $month);
        return [$own['paid_halves'], $own['details']['days']['leave'], $own['details']['days']['absent'], $own['auto_leave']];
    };
    $left = static fn (int $id, string $month): int => Leaves::balances($db, Employees::get($db, $id), $month)[$month];
    $calculate = static fn (string $month = '2026-05'): array => Payroll::calculate($db, $hr, $month);

    // Leave until May: 5 months with 1.5 days are 15 halves.
    $calculate();
    $check('absent days use up the leave that is left', [[62, 8, 0, 8], 7, 10], [$days($some), $left($some, '2026-05'), $left($some, '2026-06')]);
    $check('and are paid', 3_100_000, $slip($some)['earnings']);
    $check('without enough leave the rest is not paid', [[57, 3, 5, 3], 0], [$days($little), $left($little, '2026-05')]);
    $check('nobody gets leave in the first months', [60, 0, 2, 0], $days($new));
    $check('leave without pay stays without pay', [60, 2, 2, 2], $days($unpaid));
    $before = $days($some);
    $calculate();
    $check('calculating again gives the same', [$before, 7], [$days($some), $left($some, '2026-05')]);
    $total = Days::monthTotals($db, '2026-05', Days::between($db, '2026-05-01', '2026-05-31', $some), Settings::all($db))[$some];
    $check('the attendance page has the same days', [62, 8, 0, 8], [$total['paid'], $total['leave'], $total['absent'], $total['auto_leave']]);

    // What an admin types comes first.
    Payroll::saveTable($db, $hr, '2026-05', paidDays: [$typed => 60]);
    $check('paid days that were typed use no leave', [[60, 0, 2, 0], 15], [$days($typed), $left($typed, '2026-05')]);
    Payroll::saveTable($db, $hr, '2026-05', paidDays: [$typed => null]);
    $check('and clearing them uses it again', [62, 4, 0, 4], $days($typed));
    foreach ([0 => [58, 0, 4, 0], 2 => [60, 2, 2, 0]] as $taken => $expected) {
        LeaveRegister::saveMonth($db, $hr, '2026-05', [$typed => ['taken' => $taken]]);
        $check("leave taken that was typed stays: $taken", [$expected, 15 - $taken], [$days($typed), $left($typed, '2026-05')]);
    }
    LeaveRegister::saveMonth($db, $hr, '2026-05', [$typed => ['taken' => null]]);
    $row = array_values(array_filter(LeaveRegister::month($db, '2026-05'), static fn (array $row): bool => $row['employee']['id'] === $typed))[0];
    $check('the leave of the month', [15, 0, 4, null, 4], [$row['has'], $row['dated'], $row['adjusted'], $row['undated'], $row['taken']]);
    $register = LeaveRegister::year($db, 2026);
    LeaveRegister::import($db, $hr, Files::leaveRegister(2026, $register), 2026);
    $check('a downloaded register changes nothing', [$register, 4], [LeaveRegister::year($db, 2026), $days($typed)[3]]);

    // Approved leave comes before absences, also when it is in a later month.
    $work($some, '2026-06', 1, 2, 3);
    $calculate('2026-06');
    $check('the next month continues with what is left', [[60, 6, 0, 6], 4], [$days($some, '2026-06'), $left($some, '2026-06')]);
    $request = static fn (string $from, string $to): int => Leaves::request($db, $hr, $some, ['kind' => 'PAID', 'from_day' => $from,
        'to_day' => $to, 'half_day' => false, 'reason' => 'Test'], true);
    // June has 18 halves without the absences: 6 for the request, so 12 are left for those of May and June.
    $request('2026-06-01', '2026-06-03');
    $calculate();
    $check('a change marks the later month', true, Payroll::isOutdated($db, '2026-06'));
    $calculate('2026-06');
    $check('approved leave is not counted twice', [[62, 8, 0, 8], [60, 6, 0, 0], 4], [$days($some), $days($some, '2026-06'), $left($some, '2026-06')]);
    $july = $request('2026-07-06', '2026-07-11');
    $calculate();
    $check('approved leave of a later month comes first', [[57, 3, 5, 3], 0], [$days($some), $left($some, '2026-07')]);
    $check('and more than the balance is still refused', ValidationError::class, $error(static fn () => $request('2026-07-20', '2026-07-22')));
    Leaves::decide($db, $hr, $july, false, 'Test');
    $calculate();
    Payroll::finalize($db, $hr, '2026-05');
    $check('a final month keeps its leave', [ValidationError::class, 8], [$error(static fn () => $request('2026-07-06', '2026-07-11')), $slip($some)['auto_leave']]);
    Payroll::reopen($db, $hr, '2026-05', 'Test');

    // Leave that lapses at the end of the year does not have to wait for the next one.
    $check('leave of December is free although January needs more', 4, (static function () use ($db, $hr, $new): int {
        MonthNumbers::set($db, $hr, $new, '2026-12', ['leave_balance' => 4]);
        MonthNumbers::set($db, $hr, $new, '2027-01', ['undated_leave' => 6]);
        $halves = Leaves::available($db, Employees::get($db, $new), '2026-12', 10);
        MonthNumbers::set($db, $hr, $new, '2026-12', ['leave_balance' => null]);
        MonthNumbers::set($db, $hr, $new, '2027-01', ['undated_leave' => null]);
        return $halves;
    })());
    foreach (['switched off' => ['leave_adjusts' => 0], 'from a later month' => ['leave_adjusts_from' => '2026-06']] as $name => $rule) {
        Settings::save($db, $hr, $rule);
        $calculate();
        $check("absent days are not paid: $name", [[54, 0, 8, 0], 15], [$days($some), $left($some, '2026-05')]);
        Settings::save($db, $hr, ['leave_adjusts' => 1, 'leave_adjusts_from' => '2026-05']);
    }

    // Holidays of one employee. L3 has no leave and was absent on the 4th.
    $holidays = static function (?int $halves) use ($db, $hr, $new, $days, $slip): array {
        Payroll::saveTable($db, $hr, '2026-05', holidays: [$new => $halves]);
        return [$slip($new)['details']['days']['holidays'], $days($new)[0], $days($new)[2]];
    };
    $check('more holidays pay an absence, fewer cost a day', [[0, 60, 2], [2, 62, 0], [1, 61, 1], [6, 62, 0]],
        array_map($holidays, [null, 2, 1, 6]));
    Holidays::add($db, $hr, [['day' => '2026-05-04', 'name' => 'Test day', 'branch' => '']]);
    $check('the list of holidays, one holiday less, and the list again', [[2, 62, 0], [0, 60, 2], [2, 62, 0]], array_map($holidays, [null, 0, null]));
    $check('others keep the holidays of the list', 2, (static fn () => [$holidays(0), $slip($some)['details']['days']['holidays']][1])());
    foreach (['too many' => 63, 'negative' => -1] as $name => $halves) {
        $check("holidays are refused: $name", ValidationError::class, $error(static fn () => $holidays($halves)));
    }
    file_put_contents("$folder/may.csv", "Employee ID,SALARY/MONTH,WORKING DAY,WO,GH,No.of Worked Day,PAID LEAVE,PAYABLE DAYS\r\nL3,31000,25,5,1,25,0,31");
    SalaryImport::import($db, $hr, "$folder/may.csv", '2026-05');
    $check('the holidays of a salary sheet replace those that were typed, and can be changed', [[2, 62], [1, 61]],
        [[$slip($new)['details']['days']['holidays'], $slip($new)['paid_halves']], array_slice($holidays(1), 0, 2)]);

    // Part time
    $hours = static function (string $text): int|string {
        try {
            return Employees::parseHours($text);
        } catch (BadValue) {
            return 'wrong';
        }
    };
    $check('hours per day', [240, 270, 270, 270, 'wrong', 'wrong', 'wrong', 'wrong'],
        array_map($hours, ['4', '4.5', '4,5', '4:30', '0.5', '8', '12', 'x']));
    $check('part time needs its hours, and full time has none', array_fill(0, 3, ValidationError::class), array_map(
        static fn (array $values): string => $error(static fn () => Employees::update($db, $hr, $typed, $values)),
        [['employment' => 'PART'], ['daily_minutes' => 240], ['employment' => 'X']]));
    $check('everybody works full time at first', 'Full time', Employees::employmentLabel($slip($typed)['details']));
    // The shift of HR has 8 hours from 09:30 on. Half of it is half a day, but the whole day of a part-time job.
    Settings::save($db, $hr, ['count_days' => 'TIME']);
    Corrections::set($db, $hr, $typed, '2026-05-11', 'TIMES', '13:00', '17:10', 'Test');
    $day = static function () use ($db, $typed): array {
        $day = Days::between($db, '2026-05-11', '2026-05-11', $typed)[$typed]['2026-05-11'];
        return [$day['status'], $day['paid'], $day['late'], $day['extra']];
    };
    $check('4 hours of a full-time job', ['HD', 1, 210, 0], $day());
    Employees::update($db, $hr, $typed, ['employment' => 'PART', 'daily_minutes' => 240]);
    $check('4 hours of a part-time job', ['P', 2, 0, 10], $day());
    Settings::save($db, $hr, ['count_days' => 'PUNCH']);
    $calculate();
    $check('it is on the payslip', 'Part time, 4 hours a day', Employees::employmentLabel($slip($typed)['details']));
    $check('a payslip from before has nothing', '', Employees::employmentLabel([]));
    $check('the payslip as PDF', true, str_contains((string) file_get_contents(Files::payslips([$slip($typed), $slip($some)])), '%%EOF'));
})();
