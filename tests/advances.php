<?php
/** The advance register, and days with less time than the shift. Loaded by run.php; it needs nothing from the other files. */
declare(strict_types=1);

use Attendance\Services\Advances;
use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Leaves;
use Attendance\Services\Payroll;
use Attendance\Services\SalaryImport;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Store as AttendanceStore;
use MedCare\Actor;
use MedCare\Clock;
use MedCare\NotFoundError;
use MedCare\Spreadsheet\Sheet;
use MedCare\ValidationError;

(static function () use ($check, $error, $folder): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');
    Settings::save($db, $hr, ['count_days' => 'PUNCH', 'leave_adjusts' => 0, 'pf_esi_from' => '2026-01', 'grace_minutes' => 15,
        'leave_backdated' => 0]);
    $db->run("DELETE FROM holidays WHERE day BETWEEN '2026-05-01' AND '2026-07-31'"); // of the other files
    $department = array_flip(Shifts::departments($db))['HR'];
    $create = static function (string $code) use ($db, $hr, $department): int {
        $id = Employees::create($db, $hr, ['code' => $code, 'name' => "Advance $code", 'department_id' => $department,
            'joined_on' => '2025-01-10', 'week_off' => 0], 3_100_000, null);
        foreach (['2026-05', '2026-06', '2026-07'] as $month) {
            Payroll::calculate($db, $hr, $month, [$id => ['manual_halves' => 62]]); // the whole month
        }
        return $id;
    };
    [$once, $parts, $two, $other] = [$create('V1'), $create('V2'), $create('V3'), $create('V4')];
    $calculate = static function (string ...$months) use ($db, $hr): void {
        foreach ($months ?: ['2026-05', '2026-06', '2026-07'] as $month) {
            Payroll::calculate($db, $hr, $month);
        }
    };
    $slip = static fn (int $id, string $month = '2026-05'): array => array_column(Payroll::slips($db, $month), null, 'employee_id')[$id];
    $deducted = static fn (int $id): array => array_map(static fn (string $month): int => $slip($id, $month)['advance'],
        ['2026-05', '2026-06', '2026-07']);
    $give = static fn (int $id, int $amount, ?int $monthly = null, string $reason = 'Wedding', string $day = '2026-05-10', string $from = '2026-05'): int
        => Advances::create($db, $hr, $id, ['day' => $day, 'amount' => $amount, 'monthly' => $monthly, 'from_month' => $from, 'reason' => $reason]);
    $row = static fn (int $advance): array => array_intersect_key(Advances::get($db, $advance), ['deducted' => 1, 'left' => 1]);
    $net = $slip($once)['net'];

    // All at once, and an amount per month
    $all = $give($once, 1_000_000);
    $check('a new advance marks the draft', true, Payroll::isOutdated($db, '2026-05'));
    $installments = $give($parts, 900_000, 400_000, 'School fees');
    $calculate();
    $check('all at once', [1_000_000, 0, 0], $deducted($once));
    $check('the net salary is less', $net - 1_000_000, $slip($once)['net']);
    $check('an amount per month', [400_000, 400_000, 100_000], $deducted($parts));
    $check('nobody else pays', [0, 0, 0], $deducted($other));
    $check('the register', [['deducted' => 1_000_000, 'left' => 0], ['deducted' => 900_000, 'left' => 0]], [$row($all), $row($installments)]);
    $check('what is left after each month', [500_000, 100_000, 0], array_map(
        static fn (string $month): int => $slip($parts, $month)['details']['advance']['left'], ['2026-05', '2026-06', '2026-07']));
    $check('the reason is on the payslip', 400_000, Payroll::lines($slip($parts))[1]['Advance: School fees']);
    $calculate('2026-05', '2026-05');
    $check('calculating again gives the same', [400_000, 400_000, 100_000], $deducted($parts));

    // One month can be different
    $type = static function (?int $amount) use ($db, $hr, $parts, $calculate, $deducted): array {
        Payroll::saveTable($db, $hr, '2026-05', advances: [$parts => $amount]);
        $calculate('2026-06', '2026-07');
        return $deducted($parts);
    };
    $check('less, nothing, more and the usual amount in one month', [[100_000, 400_000, 400_000], [0, 400_000, 400_000], [850_000, 50_000, 0],
        [400_000, 400_000, 100_000]], array_map($type, [100_000, 0, 850_000, null]));
    $check('not more than the advance', ValidationError::class, $error(static fn () => $type(900_001)));
    $check('and nothing without an advance', ValidationError::class,
        $error(static fn () => Payroll::saveTable($db, $hr, '2026-05', advances: [$other => 100])));
    Payroll::saveTable($db, $hr, '2026-05', advances: [$parts => 0]);
    $check('a typed amount marks the later month', true, Payroll::isOutdated($db, '2026-06'));
    $check('paid days that were typed stay', 62, $slip($parts)['paid_halves']);
    $type(null);

    // Two advances: the oldest one is paid back first
    $first = $give($two, 500_000, 200_000, 'Rent', '2026-04-20', '2026-05');
    $second = $give($two, 300_000, null, 'Medicine', '2026-05-25', '2026-06');
    $calculate();
    $check('two advances', [200_000, 500_000, 100_000], $deducted($two));
    $check('both reasons', 'Rent, Medicine', $slip($two, '2026-06')['details']['advance']['for']);
    Payroll::saveTable($db, $hr, '2026-06', advances: [$two => 350_000]);
    $calculate('2026-07');
    $check('the oldest one first', [['deducted' => 500_000, 'left' => 0], ['deducted' => 300_000, 'left' => 0], 250_000],
        [$row($first), $row($second), $deducted($two)[2]]);

    // A salary that is too small
    $large = $give($other, 5_000_000);
    $calculate();
    $check('the salary is never below zero', [0, 5_000_000 - $net], [$slip($other)['net'], $slip($other)['details']['advance']['left']]);
    $check('the rest comes from the next one', [$net, 5_000_000 - $net, 0], $deducted($other));
    $warns = static fn (string $text): bool => str_contains(implode(' ', Payroll::warnings($db, '2026-05')), $text);
    $check('with a warning', true, $warns('too small for the whole amount of the advance'));
    Payroll::adjust($db, $hr, $slip($other)['id'], ['addition' => 100_000, 'addition_note' => 'Bonus', 'deduction' => 0, 'deduction_note' => '',
        'manual_halves' => 62]);
    $check('an addition pays back more of it', [0, $net + 100_000], [$slip($other)['net'], $slip($other)['advance']]);
    Payroll::adjust($db, $hr, $slip($other)['id'], ['addition' => 0, 'addition_note' => '', 'deduction' => 100_000,
        'deduction_note' => 'Salary advance', 'manual_halves' => 62]);
    $check('another deduction leaves less for it', [0, $net - 100_000, true],
        [$slip($other)['net'], $slip($other)['advance'], $warns('deducted twice')]);

    // Changing and deleting. A final month keeps what it has deducted.
    $values = ['day' => '2026-05-10', 'amount' => 900_000, 'monthly' => 300_000, 'from_month' => '2026-05', 'reason' => 'School'];
    Advances::change($db, $hr, $installments, $values);
    $calculate();
    $check('a changed advance', [300_000, 300_000, 300_000], $deducted($parts));
    Payroll::finalize($db, $hr, '2026-05');
    foreach (['less than was deducted' => ['amount' => 299_999, 'monthly' => null] + $values, 'nothing at all' => null] as $name => $new) {
        $check("not after a final month: $name", ValidationError::class, $error(static fn () => Advances::change($db, $hr, $installments, $new)));
    }
    Advances::change($db, $hr, $installments, ['amount' => 300_000] + $values);
    $calculate('2026-06', '2026-07');
    $check('the final month stays', [300_000, 0, 0], $deducted($parts));
    Payroll::reopen($db, $hr, '2026-05', 'Test');
    Advances::change($db, $hr, $installments, null);
    $calculate();
    $check('a deleted advance', [[0, 0, 0], NotFoundError::class], [$deducted($parts), $error(static fn () => Advances::get($db, $installments))]);
    foreach (['future' => ['day' => Clock::addDays(Clock::today(), 1), 'from_month' => '2030-01'], 'before joining' => ['day' => '2025-01-09'],
        'month before the advance' => ['from_month' => '2026-04'], 'too much per month' => ['monthly' => 900_001]] as $name => $wrong) {
        $check("refused: $name", ValidationError::class, $error(static fn () => Advances::create($db, $hr, $parts, $wrong + $values)));
    }

    // Search and Excel
    $check('search', [$all], array_column(Advances::all($db, 'V1'), 'id'));
    $check('not paid back yet', [], Advances::all($db, 'V1', true));
    $sheet = Sheet::read(Files::advances(Advances::all($db, 'Advance V')), ['Employee ID', 'Reason']);
    $check('the register in Excel', ['V1', 'Wedding', '10000'], (static function () use ($sheet): array {
        $line = array_values(array_filter($sheet->rows, static fn (array $cells): bool => ($cells[0] ?? '') === 'V1'))[0];
        return [$line[0], $line[5], (string) (float) $line[4]];
    })());
    $check('with a total', true, str_contains(json_encode($sheet->rows), '"Total"'));
    $check('an empty register', true, is_file(Files::advances([])));

    // The salary sheet of the hospital
    $before = [$deducted($two), $deducted($other)];
    SalaryImport::import($db, $hr, Files::salaryList($db, '2026-05', 'sheet', ''), '2026-05');
    $check('a downloaded sheet types no advance', [null, null], [$slip($two)['advance_manual'], $slip($other)['advance_manual']]);
    $calculate('2026-06', '2026-07');
    $check('and changes nothing', $before, [$deducted($two), $deducted($other)]);
    $import = static function (string $amount) use ($db, $hr, $folder, $slip, $two): int {
        file_put_contents("$folder/advance.csv", "Employee ID,SALARY/MONTH,ADVANCE,PAYABLE DAYS\r\nV3,31000,$amount,31");
        SalaryImport::import($db, $hr, "$folder/advance.csv", '2026-05');
        return $slip($two)['advance'];
    };
    $check('another amount in the sheet counts', [150_000, 0], [$import('1500'), $import('0')]);
    $check('more than is left is refused', ValidationError::class, $error(static fn () => $import('5001')));

    // Less time than the shift. The shift of HR has 8 hours from 09:30 on.
    $day = static function (string $in, string $out, string $date = '2026-05-12') use ($db, $hr, $once): array {
        Corrections::set($db, $hr, $once, $date, 'TIMES', $in, $out, 'Test');
        $result = Days::between($db, $date, $date, $once)[$once][$date];
        return [$result['status'], $result['short']];
    };
    $check('time below the shift', [['P', 90], ['P', 0], ['P', 16], ['P', 0], ['P', 0]], [$day('09:30', '16:00'), $day('09:30', '17:15'),
        $day('09:30', '17:14'), $day('09:30', '17:30'), $day('09:30', '20:00')]);
    $check('not on a day off', ['WP', 0], $day('09:30', '11:00', '2026-05-17'));
    Corrections::set($db, $hr, $once, '2026-05-13', 'P', null, null, 'Test');
    $day('09:30', '16:00');
    $days = Days::between($db, '2026-05-01', '2026-05-31', $once);
    $totals = Days::monthTotals($db, '2026-05', $days, Settings::all($db));
    $check('the short days of the month', [1, 90], [$totals[$once]['shorts'], $totals[$once]['short']]);
    $sheet = Sheet::read(Files::attendance('2026-05', [Employees::get($db, $once)], $days, $totals), ['Employee ID', 'Days below the shift']);
    $check('and in Excel', ['1', '1:30'], array_map(strval(...), array_slice(array_values($sheet->rows)[0], -2)));
    Settings::save($db, $hr, ['count_days' => 'TIME']);
    $check('half a day and an absence', [['HD', 240], ['A', 0]], [$day('09:30', '13:30'), $day('09:30', '10:00')]);
    Settings::save($db, $hr, ['count_days' => 'PUNCH']);
    Leaves::request($db, $hr, $once, ['kind' => 'PAID', 'from_day' => '2026-05-14', 'to_day' => '2026-05-14', 'half_day' => true,
        'reason' => 'Test'], true);
    $check('the other half of a day of leave', [['HL', 0], ['HL', 60]], [$day('09:30', '13:30', '2026-05-14'), $day('09:30', '12:30', '2026-05-14')]);
    Employees::update($db, $hr, $once, ['employment' => 'PART', 'daily_minutes' => 240]);
    $check('the hours of a part-time job', [['P', 0], ['P', 30]], [$day('10:00', '14:00'), $day('10:00', '13:30')]);
})();
