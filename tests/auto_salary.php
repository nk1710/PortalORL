<?php
/** The salary that follows from imported punches, and its changes by an admin. Loaded by run.php after master_data.php. */
declare(strict_types=1);

use Attendance\Month;
use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Leaves;
use Attendance\Services\MonthNumbers;
use Attendance\Services\Payroll;
use Attendance\Services\Punches;
use Attendance\Services\SalaryImport;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Store as AttendanceStore;
use Attendance\TableForm;
use MedCare\Actor;
use MedCare\Clock;
use MedCare\ValidationError;

(static function () use ($check, $error, $folder): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');
    Settings::save($db, $hr, ['count_days' => 'PUNCH', 'pf_esi_from' => '2026-12']);
    $departments = array_flip(Shifts::departments($db));
    // The shift of HR is from 09:30 to 17:30, and Sunday is off.
    $create = static fn (string $code, ?int $gross, string $department = 'HR'): int => Employees::create($db, $hr, ['code' => $code,
        'device_code' => "9$code", 'name' => "Person $code", 'department_id' => $departments[$department],
        'joined_on' => '2025-01-10', 'week_off' => 0], $gross, $gross === null ? null : intdiv($gross * 2, 5));
    [$full, $some, $absent, $unpaid] = [$create('S1', 3_000_000), $create('S2', 1_500_000), $create('S3', 2_400_000), $create('S4', null)];

    // September 2026 has 30 days and 4 Sundays. S1 came every day, but forgot a punch on the 8th and stayed for 2 hours
    // on the 9th. S2 came until the 15th. The last night of S5 ends in October.
    $night = $create('S5', 3_000_000, 'Nursing');
    $punches = [];
    for ($day = 1; $day <= 30; $day++) {
        $date = sprintf('2026-09-%02d', $day);
        if (date('w', strtotime($date)) !== '0') {
            $punches[] = "9S1,$date,09:25," . match ($day) { 8 => '', 9 => '11:30', default => '17:40' };
            $punches[] = $day <= 15 ? "9S2,$date,09:31,17:31" : '';
        }
        $punches[] = "9S5,$date,19:55,08:05";
    }
    $punches[] = '9S4,2026-09-01,09:31,17:31';
    $file = static function (string $name, array $lines) use ($folder): string {
        file_put_contents("$folder/$name", implode("\r\n", ['Emp Code,Date,In Time,Out Time', ...array_filter($lines)]));
        return "$folder/$name";
    };
    $september = $file('september.csv', $punches);
    $result = Punches::import($db, $hr, $september, 'september.csv', false);
    $check('months of a file', ['2026-09', '2026-10'], $result['months']);
    $check('only a month with attendance gets a salary', ['2026-09'], Payroll::follow($db, $result['months']));
    $check('the month after a night at the end is not started', null, Payroll::month($db, '2026-10'));
    $slips = static fn (string $month = '2026-09'): array => array_column(Payroll::slips($db, $month), null, 'employee_id');
    $codes = static fn (array $rows): array => array_values(array_intersect(array_column($rows, 'code'), ['S1', 'S2', 'S3', 'S4', 'S5']));
    $check('only employees with attendance and a salary get a payslip', [[$full, $some, $night], ['S3', 'S4']],
        [array_keys($slips()), $codes(Payroll::withoutPayslip($db, '2026-09'))]);

    // Every day with a punch is a full day.
    $days = Days::between($db, '2026-09-01', '2026-09-30', $full)[$full];
    $check('a forgotten punch stays visible and counts', ['MP', 2, 'P', 2],
        [$days['2026-09-08']['status'], $days['2026-09-08']['paid'], $days['2026-09-09']['status'], $days['2026-09-09']['paid']]);
    // The Sunday of the week in which S2 left still counts, but that of the week after it does not.
    $check('paid days and salary', [[60, 3_000_000], [32, 800_000], [60, 3_000_000]], array_map(
        static fn (array $slip): array => [$slip['paid_halves'], $slip['net']], array_values($slips())));
    Settings::save($db, $hr, ['count_days' => 'TIME']);
    $check('the time can count instead', ['MP', 0, 'A', 0], (static function () use ($db, $full): array {
        $days = Days::between($db, '2026-09-08', '2026-09-09', $full)[$full];
        return [$days['2026-09-08']['status'], $days['2026-09-08']['paid'], $days['2026-09-09']['status'], $days['2026-09-09']['paid']];
    })());
    Settings::save($db, $hr, ['count_days' => 'PUNCH']);
    foreach (['PAID' => ['HL', 2, 1, 1], 'UNPAID' => ['MP', 1, 1, 0]] as $kind => $expected) {
        $request = Leaves::request($db, $hr, $full, ['kind' => $kind, 'from_day' => '2026-09-08', 'to_day' => '2026-09-08',
            'half_day' => true, 'reason' => 'Test'], true);
        $day = Days::between($db, '2026-09-08', '2026-09-08', $full)[$full]['2026-09-08'];
        $check("half a day of leave leaves half a day of work: $kind", $expected, [$day['status'], $day['paid'], $day['worked'], $day['leave']]);
        Leaves::decide($db, $hr, $request, false, 'Test');
    }
    $now = time() - 3600;
    $import = (int) $db->value("SELECT id FROM punch_imports WHERE file_name = 'september.csv'");
    $db->insert('punches', ['employee_id' => $absent, 'at' => date('Y-m-d H:i', $now), 'import_id' => $import]);
    $check('somebody who came an hour ago is working now', 'IN',
        Days::between($db, date('Y-m-d', $now), date('Y-m-d', $now), $absent)[$absent][date('Y-m-d', $now)]['status']);
    $db->run('DELETE FROM punches WHERE employee_id = ?', [$absent]);

    // Changes follow, and an open payslip keeps its address.
    $check('a change makes the salary out of date', [false, true, false], (static function () use ($db, $hr, $some): array {
        Payroll::calculate($db, $hr, '2026-09');
        $before = Payroll::isOutdated($db, '2026-09');
        Corrections::set($db, $hr, $some, '2026-09-16', 'P', null, null, 'Test');
        $after = Payroll::isOutdated($db, '2026-09');
        Payroll::calculate($db, $hr, '2026-09');
        return [$before, $after, Payroll::isOutdated($db, '2026-09')];
    })());
    $before = $slips();
    Payroll::adjust($db, $hr, $before[$some]['id'], ['addition' => 10_000, 'addition_note' => 'Bonus', 'deduction' => 0, 'deduction_note' => '']);
    Payroll::calculate($db, $hr, '2026-09');
    $check('payslips keep their id and what was entered', [array_column($before, 'id'), 860_000],
        [array_column($slips(), 'id'), $slips()[$some]['net']]);

    // The salary table: monthly salary, paid days, and somebody without attendance
    $table = static fn (array $gross = [], array $paidDays = [], array $daysOff = [], string $month = '2026-09'): array
        => Payroll::saveTable($db, $hr, $month, [], $daysOff, $gross, $paidDays);
    $salary = static fn (int $id, string $month): ?array => array_intersect_key(Employees::salary($db, $id, $month) ?? [], ['gross' => 1, 'basic' => 1]) ?: null;
    $table([$full => 3_500_000, $some => 1_500_000]);
    $check('a new salary counts from its month on and keeps the share of basic',
        [['gross' => 3_000_000, 'basic' => 1_200_000], ['gross' => 3_500_000, 'basic' => 1_400_000], ['gross' => 3_500_000, 'basic' => 1_400_000], 3_500_000],
        [$salary($full, '2026-08'), $salary($full, '2026-09'), $salary($full, '2027-05'), $slips()[$full]['net']]);
    $check('the same amount is not a new salary', 1, count(Employees::salaries($db, $some)));
    $table([$unpaid => 1_200_000]);
    $check('a missing salary can be entered in the table', [true, 80_000], [isset($slips()[$unpaid]), $slips()[$unpaid]['net']]);
    $table([], [$absent => 20]);
    $check('paid days make a payslip without attendance', [20, 800_000], [$slips()[$absent]['paid_halves'], $slips()[$absent]['net']]);
    $table([], [$absent => null]);
    $check('and clearing them removes it', false, isset($slips()[$absent]));
    $check('paid days and days off in one step', [[], 50, 4], (static function () use ($table, $slips, $some): array {
        $stay = $table([], [$some => 50], [$some => 4]);
        return [$stay, $slips()[$some]['paid_halves'], $slips()[$some]['details']['days']['off']];
    })());
    $check('paid days of an admin stay when the days off change', [['Person S2'], 50],
        [$table([], [$some => 50], [$some => 6]), $slips()[$some]['paid_halves']]);
    $check('without paid days the attendance counts again', [[], 34], [$table([], [$some => null], [$some => null]), $slips()[$some]['paid_halves']]);
    foreach (['too many' => 61, 'negative' => -1] as $name => $halves) {
        $check("paid days are refused: $name", [ValidationError::class, 3_500_000], [$error(static fn ()
            => $table([$full => 4_000_000], [$full => $halves])), $salary($full, '2026-09')['gross']]);
    }
    $check('a month that has not started has no salary table', ValidationError::class,
        $error(static fn () => $table([], [$full => 2], [], Month::add(Month::current(), 1))));

    // An old page of the table only saves what was typed in it.
    $form = new TableForm();
    foreach ([1 => ['4', true], 2 => ['', false], 3 => ['5', true]] as $id => [$days, $hasPf]) {
        $form->value('off', $id, $days);
        $form->ticked('pf', $id, $hasPf);
    }
    preg_match('/name="shown" value="([^"]*)"/', $form->end(), $shown);
    $_POST = ['off' => [1 => '4', 2 => ' 3 ', 3 => ''], 'pf' => ['2', '3'], 'shown' => html_entity_decode($shown[1])];
    $read = static fn (): array => TableForm::numbers('off', [1 => 'A', 2 => 'B', 3 => 'C'], 'days', Leaves::parseDays(...));
    $check('a table that was cut off is refused', ValidationError::class, $error($read));
    $_POST['complete'] = '1';
    $check('a table gives only what was changed', [[2 => 6, 3 => null], [1 => false, 2 => true]], [$read(), TableForm::ticks('pf')]);
    $_POST['off'][3] = 'x';
    $check('after a mistake it shows what was typed', ['x', '', ' checked', true], [$form->value('off', 3, '6'), $form->ticked('pf', 1, true),
        $form->ticked('pf', 2, false), str_contains(html_entity_decode($form->end()), '"3":"5"')]);
    $_POST = [];

    // Leave without dates is attendance too.
    MonthNumbers::save($db, $hr, '2026-09', [$absent => ['undated_leave' => 4]]);
    $check('somebody on leave gets a payslip', 4, $slips()[$absent]['paid_halves'] ?? null);
    MonthNumbers::save($db, $hr, '2026-09', [$absent => ['undated_leave' => null]]);

    // Importing again, a final month, and taking the file back
    $table([], [$some => 40]);
    $again = Punches::import($db, $hr, $september, 'september.csv', false);
    $check('importing the same file again keeps the changes', [0, ['2026-09'], 40], [$again['added'],
        Payroll::follow($db, $again['months']), $slips()[$some]['paid_halves']]);
    $check('a month without its last days is noticed', [0, 1], (static function () use ($db, $hr): array {
        $count = static fn (): int => count(array_filter(Payroll::warnings($db, '2026-09'),
            static fn (string $warning): bool => str_contains($warning, 'last punch')));
        $complete = $count();
        $rows = $db->all("SELECT * FROM punches WHERE at >= '2026-09-30' AND at < '2026-10-01'");
        $db->run("DELETE FROM punches WHERE at >= '2026-09-30' AND at < '2026-10-01'");
        $result = [$complete, $count()];
        foreach ($rows as $row) {
            $db->insert('punches', $row);
        }
        return $result;
    })());
    Payroll::finalize($db, $hr, '2026-09');
    $net = $slips()[$full]['net'];
    $check('a final month does not follow', [[], $net, ValidationError::class], [Payroll::follow($db, ['2026-09']), $slips()[$full]['net'],
        $error(static fn () => $table([$full => 9_000_000]))]);
    $closed = Punches::import($db, $hr, $september, 'september.csv', false);
    $check('punches of a final month are left out', [['2026-10'], true], [$closed['months'], str_contains(implode(' ', $closed['warnings']), 'is final')]);
    Payroll::reopen($db, $hr, '2026-09', 'Test');
    $table([], [$some => null]);
    Corrections::set($db, $hr, $some, '2026-09-16', '', null, null, 'Test');
    $check('without its punches the salary is gone, except what an admin has entered', [['2026-09', '2026-10'], ['2026-09'], [$some]],
        (static function () use ($db, $hr, $import, $slips): array {
            $months = Punches::undo($db, $hr, $import);
            return [$months, Payroll::follow($db, $months), array_keys($slips())];
        })());

    // This month and the last one follow by themselves, older ones wait for an admin.
    $today = Clock::today();
    Corrections::set($db, $hr, $full, $today, 'P', null, null, 'Test');
    $old = Payroll::month($db, '2026-09')['calculated_after'];
    Payroll::refresh($db);
    $check('the salary of this month is made with the first attendance', [true, false, true, $old], [isset($slips(Month::current())[$full]),
        isset($slips(Month::current())[$absent]), Payroll::isOutdated($db, '2026-09'), Payroll::month($db, '2026-09')['calculated_after']]);
    Employees::setSalary($db, $hr, $full, Month::current(), 6_000_000, null);
    Payroll::refresh($db);
    $check('and follows every change', 6_000_000, $slips(Month::current())[$full]['gross']);
    Corrections::set($db, $hr, $full, $today, '', null, null, 'Test');
    Payroll::refresh($db);
    $check('without attendance the month disappears again', null, Payroll::month($db, Month::current()));

    // A salary sheet also has people without a salary or without attendance.
    file_put_contents("$folder/sheet.csv", implode("\r\n", ['Employee ID,SALARY/MONTH,PAYABLE DAYS', 'S3,26000,15', 'S5,31000,', "S4,13000,31"]));
    SalaryImport::import($db, $hr, "$folder/sheet.csv", '2026-08');
    $check('a salary sheet makes the payslips of everybody with days in it', [[$absent => 1_258_100, $unpaid => 1_300_000], 3_100_000],
        [array_column($slips('2026-08'), 'net', 'employee_id'), $salary($night, '2026-08')['gross']]);
    $check('a decimal comma in days', [15, 15, 15], [Leaves::parseDays('7,5'), Leaves::parseDays('7.5'), Leaves::parseDays(7.5)]);
})();
