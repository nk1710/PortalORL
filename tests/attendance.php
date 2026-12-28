<?php
/** Rules of attendance, leave and salary. Loaded by run.php, which gives $check, $error and $folder. */
declare(strict_types=1);

use Attendance\Month;
use Attendance\Services\Accounts;
use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Holidays;
use Attendance\Services\LeaveRegister;
use Attendance\Services\Leaves;
use Attendance\Services\MonthNumbers;
use Attendance\Services\Payroll;
use Attendance\Services\Punches;
use Attendance\Services\SalaryImport;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Store as AttendanceStore;
use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\PinError;
use MedCare\Spreadsheet\Sheet;
use MedCare\Units;
use MedCare\ValidationError;

(static function () use ($check, $error, $folder): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');

    // Setup and logins
    // run.php has changed the password and the PIN of the shared admin.
    $owner = ['username' => 'owner', 'password' => 'new-horse-pass', 'pin' => '9513'];
    $setup = static fn (array $changes): callable => static fn ()
        => Accounts::setup($db, $changes + $owner, 'hrteam', 'battery-staple', 'battery-staple');
    $check('attendance setup needs the MedCare password', ValidationError::class, $error($setup(['password' => 'wrong'])));
    $check('attendance setup needs the admin PIN', PinError::class, $error($setup(['pin' => '1111'])));
    $setup([])();
    $check('attendance setup works once', ValidationError::class, $error($setup([])));
    $check('admin login', [1, null, null], [Accounts::checkAdmin($db, 'HRTEAM', 'battery-staple'),
        Accounts::checkAdmin($db, 'hrteam', 'correct-horse'), Accounts::checkAdmin($db, 'owner', 'new-horse-pass')]);

    // All attendance is in January 2026 and later months of the past, so the tests do not depend on today.
    $departments = array_flip(Shifts::departments($db));
    $create = static function (string $code, array $values, int $gross, ?int $basic = null) use ($db, $hr, $departments): int {
        $department = $departments[$values['department'] ?? 'Accounts'];
        return Employees::create($db, $hr, ['code' => $code, 'name' => "Person $code", 'branch' => 'palwal',
            'department_id' => $department, 'joined_on' => '2025-01-10'] + $values, $gross, $basic);
    };
    $check('first employee ID', 'ORL001', Employees::nextCode($db));
    $accountant = $create('ORL001', ['device_code' => '00012', 'week_off' => 0], 2_100_000);
    $nurse = $create('ORL002', ['device_code' => '13', 'department' => 'Nursing'], 6_000_000);
    $check('next employee ID', 'ORL003', Employees::nextCode($db));
    $check('an employee ID is used once', ValidationError::class, $error(static fn () => $create('orl001', [], 100)));
    $check('a biometric ID is used once', ValidationError::class,
        $error(static fn () => $create('ORL003', ['device_code' => '13'], 100)));
    $check('basic is half of the gross unless it is entered', 1_050_000, Employees::salary($db, $accountant, '2026-01')['basic']);

    $password = Accounts::resetEmployee($db, $hr, Employees::get($db, $accountant));
    $check('employee login', [$accountant, null], [Accounts::checkEmployee($db, 'orl001', $password),
        Accounts::checkEmployee($db, 'ORL002', $password)]);
    $check('first names', ['rahul', 'irfan', 'sharma', 'asha', 'om'], array_map(Employees::firstName(...),
        ['Mr. Rahul Singh', 'Md. Irfan', 'Dr A. K. Sharma', 'ASHA', 'Om']));
    $check('an employee without a login cannot log in', null, Accounts::checkEmployee($db, 'ORL002', ''));

    // Punches into duties
    $shiftsOf = static fn (string $name): array => array_filter(Shifts::all($db),
        static fn (array $shift): bool => $shift['department'] === $name);
    $duties = static fn (array $punches, string $department = 'Nursing'): array => Days::duties($punches, $shiftsOf($department));
    $check('a night shift is one duty', [['2026-01-05 19:55', '2026-01-06 08:05', 2], ['2026-01-06 19:50', '2026-01-07 08:00', 2]],
        $duties(['2026-01-06 08:05', '2026-01-05 19:55', '2026-01-06 19:50', '2026-01-07 08:00']));
    $check('morning and night of one day are two duties', 2,
        count($duties(['2026-01-05 08:00', '2026-01-05 14:05', '2026-01-05 19:55', '2026-01-06 08:05'])));
    $check('a double punch counts once', [['2026-01-05 08:00', '2026-01-05 14:00', 2]],
        $duties(['2026-01-05 08:00', '2026-01-05 08:02', '2026-01-05 14:00']));
    $week = static function (string $in, string $out, int $nextDay, array $without): array {
        $punches = [];
        for ($day = 5; $day <= 10; $day++) {
            $punches[] = sprintf('2026-01-%02d %s', $day, $in);
            $punches[] = sprintf('2026-01-%02d %s', $day + $nextDay, $out);
        }
        return array_values(array_diff($punches, $without));
    };
    $starts = static fn (array $duties): array => array_count_values(array_map(
        static fn (array $duty): string => ($duty[2] > 1 ? 'full ' : 'single ') . substr($duty[0], 11), $duties));
    foreach (['Nursing', 'Housekeeping'] as $department) {
        $check("nights in $department stay nights after a forgotten punch in the evening", ['full 19:58' => 5, 'single 08:06' => 1],
            $starts($duties($week('19:58', '08:06', 1, ['2026-01-07 19:58']), $department)));
        $check("nights in $department stay nights after a forgotten punch in the morning", ['full 19:58' => 5, 'single 19:58' => 1],
            $starts($duties($week('19:58', '08:06', 1, ['2026-01-08 08:06']), $department)));
    }
    $check('12 hour days stay days after a forgotten punch', ['full 07:58' => 5, 'single 07:58' => 1],
        $starts($duties($week('07:58', '20:06', 0, ['2026-01-10 20:06']), 'Housekeeping')));
    foreach (['Nursing', 'Front office'] as $department) {
        $check("days of two shifts in $department are not nights", ['full 08:10' => 6],
            $starts($duties($week('08:10', '20:05', 0, []), $department)));
        $check("nights in $department stay nights", ['full 19:58' => 6], $starts($duties($week('19:58', '08:06', 1, []), $department)));
    }
    $check('punches for a break do not divide a duty', [['2026-01-05 08:00', '2026-01-05 16:05', 4]],
        $duties(['2026-01-05 08:00', '2026-01-05 12:30', '2026-01-05 13:10', '2026-01-05 16:05'], 'Front office'));
    $check('without shifts the length counts', 2,
        count(Days::duties(['2026-01-05 09:00', '2026-01-05 17:00', '2026-01-06 09:00', '2026-01-06 17:00'], [])));
    $check('a forgotten punch does not join two days', 2, count($duties(['2026-01-05 08:00', '2026-01-06 08:00'])));

    // Import of the biometric report in its usual forms
    $csv = static function (string $name, array $lines) use ($folder): string {
        file_put_contents("$folder/$name", implode("\r\n", $lines));
        return "$folder/$name";
    };
    $rows = ['Daily attendance report', 'Emp Code,Name,Date,In Time,Out Time,Status'];
    $bad = 'x1,Unknown,05/01/2026,09:30,17:30,P';
    for ($day = 1; $day <= 31; $day++) {
        $date = sprintf('%02d/01/2026', $day);
        $isSunday = date('w', mktime(0, 0, 0, 1, $day, 2026)) === '0';
        // The accountant is off on Sundays, absent on the 6th, came late on the 7th, and forgot a punch on the 8th.
        $rows[] = match (true) {
            $isSunday, $day === 6 => "12,A,$date,00:00,00:00,A",
            $day === 7 => "12,A,$date,10:15,17:35,P",
            $day === 8 => "12,A,$date,09:20,,P",
            $day === 9 => "12,A,$date,09:30,14:00,HD",
            default => "12,A,$date,09:28,17:31,P",
        };
        // The nurse works at night, without a fixed day off, and was away on the 14th.
        if ($day !== 14) {
            $rows[] = "13,B,$date,07:55 PM,08:05 AM,P";
        }
    }
    $file = $csv('january.csv', [...$rows, $bad]);
    $result = Punches::import($db, $hr, $file, 'january.csv', false);
    $check('only known employees get punches', ['2026-01-01', '2026-02-01', 1, true],
        [$result['from'], $result['to'], count($result['warnings']), str_contains($result['warnings'][0], 'x1')]);
    $again = Punches::import($db, $hr, $file, 'january.csv', false);
    $check('the same file adds nothing twice', [0, $result['added']], [$again['added'], $again['known']]);
    $read = static fn (string $name, array $lines, bool $monthFirst = false): array
        => array_column(Punches::read($csv($name, $lines), $monthFirst)[0], 1);
    $check('one punch per row', ['2026-01-05 08:01', '2026-01-05 14:03'], $read('log.csv',
        ['AC-No.,Name,Date/Time', '13,B,05-01-2026 08:01:22', '13,B,2026-01-05 14:03:00']));
    $check('date and time in two columns, month first', ['2026-01-31 20:15'],
        $read('log2.csv', ['EnrollNo;Date;Time', '13;01/31/2026;8:15 PM'], true));
    $check('a list of punches over midnight', ['2026-01-05 19:55', '2026-01-06 08:05'],
        $read('log3.csv', ["Employee Code\tAttendance Date\tPunch Records", "13\t05-Jan-2026\t19:55:in(1),08:05:out(1),"]));
    $month = static fn (string $name, string $period, array $days, array $cells): array => $read($name,
        ["Oct'25", "Duration:,$period,,Printed :,02/11/2025", 'No.,Name,' . implode(',', $days), ',,We,Th,Fr', '13,B,' . implode(',', $cells)]);
    $check('a month with one column per day, and a night over midnight',
        ['2025-10-01 19:55', '2025-10-02 08:05', '2025-10-02 19:50', '2025-10-03 00:23'],
        $month('grid.csv', '01/10/2025 ~ 31/10/2025', range(1, 31), ['19:55', '08:05 19:50', '00:23']));
    $check('a period over the end of a month', ['2025-10-31 08:00', '2025-11-01 08:01'],
        $month('grid2.csv', '30/10/2025 ~ 02/11/2025', [30, 31, 1, 2], ['', '08:00', '08:01', '']));
    foreach (['no period' => '', 'days outside the period' => '05/10/2025 ~ 06/10/2025', 'month first' => '10/01/2025 ~ 10/31/2025'] as $name => $period) {
        $check("a month report with $name is refused", ValidationError::class,
            $error(static fn () => $month('grid3.csv', $period, range(1, 31), ['08:00'])));
    }
    $check('a report without ID or date is refused', ValidationError::class, $error(static fn () => $read('log4.csv', ['A,B', '1,2'])));
    $check('a wrong order of day and month is noticed', ValidationError::class,
        $error(static fn () => $read('log5.csv', ['Emp Code,Date/Time', '13,05/13/2026 08:00'])));

    // Days of the accountant, counted by time
    Settings::save($db, $hr, ['count_days' => 'TIME']);
    $days = Days::between($db, '2026-01-01', '2026-01-31', $accountant)[$accountant];
    $status = static fn (string $day): string => $days["2026-01-$day"]['status'];
    $check('status of each kind of day', ['P', 'WO', 'A', 'P', 'MP', 'HD'],
        array_map($status, ['05', '04', '06', '07', '08', '09']));
    $check('late beyond the allowed minutes', [45, 0], [$days['2026-01-07']['late'], $days['2026-01-05']['late']]);
    $settings = Settings::all($db);
    $total = Days::totals($days, $settings);
    $check('31 days without 1 absence, 1 missing punch and half a day', [57, 5, 1], [$total['paid'], $total['absent'], $total['missing']]);
    $check('three late days can cost half a day', 56,
        Days::totals($days, ['lates_per_half_day' => 1] + $settings)['paid']);
    $nights = Days::between($db, '2026-01-01', '2026-01-31', $nurse)[$nurse];
    $check('a night belongs to the day on which it starts', ['P', '2026-01-31 19:55', '2026-02-01 08:05', 'Night', 730],
        [$nights['2026-01-31']['status'], $nights['2026-01-31']['in'], $nights['2026-01-31']['out'],
            $nights['2026-01-31']['shift']['name'], $nights['2026-01-31']['minutes']]);
    $check('the first day of a period does not cut a row of nights', '2026-01-19 19:55',
        Days::between($db, '2026-01-19', '2026-01-19', $nurse)[$nurse]['2026-01-19']['in']);
    $check('the one absence of a week is the day off', 'WO', $nights['2026-01-14']['status']);
    $february = Days::between($db, '2026-02-01', '2026-02-28', $accountant)[$accountant];
    $check('a month of absence has no paid day off', ['A', 0],
        [$february['2026-02-08']['status'], Days::totals($february, $settings)['paid']]);

    // Corrections and requests
    Corrections::request($db, new Actor($accountant, 'ORL001'), $accountant, '2026-01-08', '09:30', '17:30', 'Forgot');
    $check('one open request per day', ValidationError::class, $error(static fn ()
        => Corrections::request($db, new Actor($accountant, 'ORL001'), $accountant, '2026-01-08', '09:30', '17:30', 'Again')));
    $check('a request alone changes nothing', 'MP',
        Days::between($db, '2026-01-08', '2026-01-08', $accountant)[$accountant]['2026-01-08']['status']);
    Corrections::decide($db, $hr, 1, true, '');
    $check('an approved request counts', 'P',
        Days::between($db, '2026-01-08', '2026-01-08', $accountant)[$accountant]['2026-01-08']['status']);
    $check('a request is decided once', NotFoundError::class, $error(static fn () => Corrections::decide($db, $hr, 1, false, '')));

    // Leave: 1.5 days per month from the seventh month, joined in January 2025
    $balances = Leaves::balances($db, Employees::get($db, $accountant), '2026-02');
    $check('no leave in the first six months', [0, 3, 18, 3],
        [$balances['2025-06'], $balances['2025-07'], $balances['2025-12'], $balances['2026-01']]);
    $leave = ['kind' => 'PAID', 'from_day' => '2026-01-06', 'to_day' => '2026-01-06', 'half_day' => false, 'reason' => 'Ill'];
    $check('more leave than the balance is refused', ValidationError::class, $error(static fn ()
        => Leaves::request($db, $hr, $accountant, ['from_day' => '2026-01-05'] + $leave)));
    $request = Leaves::request($db, new Actor($accountant, 'ORL001'), $accountant, $leave);
    $check('overlapping requests are refused', ValidationError::class,
        $error(static fn () => Leaves::request($db, $hr, $accountant, ['kind' => 'UNPAID'] + $leave)));
    $check('waiting leave is not used yet', 3, Leaves::balances($db, Employees::get($db, $accountant), '2026-01')['2026-01']);
    Leaves::decide($db, $hr, $request, true, '');
    $day = Days::between($db, '2026-01-06', '2026-01-06', $accountant)[$accountant]['2026-01-06'];
    $check('approved leave is paid and used', ['L', 2, 1],
        [$day['status'], $day['paid'], Leaves::balances($db, Employees::get($db, $accountant), '2026-01')['2026-01']]);
    $check('nobody can cancel the leave of another employee', NotFoundError::class,
        $error(static fn () => Leaves::cancel($db, new Actor($nurse, 'ORL002'), $nurse, $request)));
    MonthNumbers::set($db, $hr, $nurse, '2025-12', ['leave_balance' => 9]);
    $check('an entered balance, lapsing at the end of the year', [9, 3],
        array_values(array_slice(Leaves::balances($db, Employees::get($db, $nurse), '2026-01'), -2)));

    // Holidays
    $check('holiday list', 2, Holidays::add($db, $hr, Holidays::read($csv('holidays.csv',
        ['Date,Holiday,Branch', '26-01-2026,Republic Day,', '14/01/2026,Makar Sankranti,CR Park']))));
    $check('a holiday is paid, and work on it is noticed', ['HP', 2, 2], (static function () use ($db, $accountant): array {
        $day = Days::between($db, '2026-01-26', '2026-01-26', $accountant)[$accountant]['2026-01-26'];
        return [$day['status'], $day['paid'], $day['extra_halves']];
    })());
    $check('a holiday of another branch does not count', '',
        Days::between($db, '2026-01-14', '2026-01-14', $accountant)[$accountant]['2026-01-14']['holiday']);

    // Salary
    $full = ['paid' => 62, 'extra_halves' => 0];
    $pay = static fn (int $gross, int $basic, array $total = [], array $rules = [], bool $esi = true): array
        => Payroll::compute(['gross' => $gross, 'basic' => $basic], $total + $full, 31, $rules + $settings, true, $esi);
    $slip = $pay(2_100_000, 1_050_000);
    $check('₹21,000: basic, HRA, special, PF and ESIC', [1_050_000, 525_000, 525_000, 126_000, 15_800, 68_300],
        [$slip['basic_pay'], $slip['hra_pay'], $slip['special_pay'], $slip['pf'], $slip['esi'], $slip['employer_esi']]);
    $check('PF stops at a basic of ₹25,000', [300_000, 300_000],
        [$pay(5_000_000, 2_500_000)['pf'], $pay(9_000_000, 4_500_000)['pf']]);
    $half = $pay(3_100_000, 1_550_000, ['paid' => 31], [], false);
    $check('half a month is half the salary', [1_550_000, 0], [$half['basic_pay'] + $half['hra_pay'] + $half['special_pay'], $half['esi']]);
    $thirty = $pay(3_000_000, 1_500_000, ['paid' => 60], ['salary_days' => 'THIRTY'], false);
    $check('one unpaid day of 30', 2_900_000, $thirty['basic_pay'] + $thirty['hra_pay'] + $thirty['special_pay']);
    $check('a high basic leaves less for HRA', [2_000_000, 100_000, 0], array_values(array_intersect_key(
        $pay(2_100_000, 2_000_000), ['basic_pay' => 1, 'hra_pay' => 1, 'special_pay' => 1])));
    $check('double pay for work on a day off', 200_000,
        $pay(3_100_000, 1_550_000, ['extra_halves' => 2], ['off_work_percent' => 200])['extra_pay']);

    $check('salary needs a calculation first', ValidationError::class, $error(static fn () => Payroll::finalize($db, $hr, '2026-01')));
    Settings::save($db, $hr, ['pf_esi_from' => '2026-01']);
    Payroll::calculate($db, $hr, '2026-01');
    $slips = array_column(Payroll::slips($db, '2026-01'), null, 'employee_id');
    // 31 days: work on Republic Day replaces the half of the 9th that is missing. The other half is extra.
    $check('payslip of the accountant', [62, 62, 2_100_000, 1],
        [$slips[$accountant]['paid_halves'], $slips[$accountant]['total_halves'], $slips[$accountant]['earnings'],
            $slips[$accountant]['details']['days']['extra_halves']]);
    $check('a note is needed for an addition', ValidationError::class, $error(static fn () => Payroll::adjust($db, $hr,
        $slips[$accountant]['id'], ['addition' => 5000, 'addition_note' => '', 'deduction' => 0, 'deduction_note' => ''])));
    Payroll::adjust($db, $hr, $slips[$accountant]['id'],
        ['addition' => 50_000, 'addition_note' => 'Bonus', 'deduction' => 20_000, 'deduction_note' => 'Advance']);
    Payroll::calculate($db, $hr, '2026-01');
    $slip = array_column(Payroll::slips($db, '2026-01'), null, 'employee_id')[$accountant];
    $check('additions and deductions survive a new calculation', $slips[$accountant]['net'] + 30_000, $slip['net']);
    $check('employees see no draft', [], Payroll::slipsOf($db, $accountant));
    Payroll::finalize($db, $hr, '2026-01');
    $check('employees see their own final payslip', [[$accountant], [$nurse]],
        [array_column(Payroll::slipsOf($db, $accountant), 'employee_id'), array_column(Payroll::slipsOf($db, $nurse), 'employee_id')]);
    foreach ([
        'attendance' => static fn () => Corrections::set($db, $hr, $accountant, '2026-01-09', 'P', null, null, 'Change'),
        'leave' => static fn () => Leaves::decide($db, $hr, $request, false, ''),
        'roster' => static fn () => Shifts::saveRoster($db, $hr, [], '2026-01-26', '2026-02-01'),
        'holidays' => static fn () => Holidays::delete($db, $hr, 1),
        'salary' => static fn () => Employees::setSalary($db, $hr, $accountant, '2026-01', 100, null),
        'calculation' => static fn () => Payroll::calculate($db, $hr, '2026-01'),
        'punches' => static fn () => Punches::undo($db, $hr, (int) $db->value('SELECT MIN(id) FROM punch_imports WHERE is_mobile = 0')),
    ] as $name => $change) {
        $check("a final month is closed for $name", ValidationError::class, $error($change));
    }
    Employees::setSalary($db, $hr, $accountant, '2026-02', 2_400_000, null);
    $check('a rise does not change an old payslip', 2_100_000, Payroll::slip($db, $slip['id'])['gross']);
    Payroll::calculate($db, $hr, '2026-02');
    Corrections::set($db, $hr, $accountant, '2026-02-10', 'P', null, null, 'Worked outside');
    Payroll::calculate($db, $hr, '2026-02');
    $february = array_column(Payroll::slips($db, '2026-02'), null, 'employee_id')[$accountant];
    $check('ESIC stays until the end of the half year after a rise', true, $february['esi'] > 0);
    Payroll::reopen($db, $hr, '2026-01', 'Correction');
    $check('an open month can change again', 'none', $error(static fn () => Corrections::set($db, $hr, $accountant,
        '2026-01-09', 'P', null, null, 'Change')));

    // Files
    $pdf = Files::payslips(Payroll::slips($db, '2026-01'));
    $bytes = (string) file_get_contents($pdf);
    $check('payslips as PDF with one page each', [true, 2], [str_starts_with($bytes, '%PDF-1.4') && str_contains($bytes, 'Person ORL001'),
        substr_count($bytes, '/Type /Page ')]);
    $list = Files::salaryList($db, '2026-01', 'salary', '');
    $sheet = Sheet::read($list, ['employeeid', 'netsalary']);
    $last = array_values(array_filter($sheet->rows, static fn (array $row): bool => $row[0] === 'Total'))[0];
    $check('the salary register has everybody, the total and the holidays',
        [4, array_sum(array_column(Payroll::slips($db, '2026-01'), 'net'))],
        [count($sheet->rows), (int) round($last[array_search('Net salary', $sheet->headers, true)] * 100)]);
    foreach (['bank', 'pf', 'esic'] as $name) {
        $check("$name list", true, filesize(Files::salaryList($db, '2026-01', $name, 'palwal')) > 1000);
    }
    $check('amount in words', ['Rupees nineteen thousand five hundred eighty two only', 'Rupees one lakh five only'],
        [Files::words(19582), Files::words(100005)]);

    // Staff list
    $sample = Files::staffSample();
    $check('the sample staff list can be imported', '1 employee(s) added.', Employees::import($db, $hr, $sample));
    $person = $db->row("SELECT * FROM employees WHERE code = 'ORL003'");
    $check('values of the staff list', ['12' === $person['device_code'], '2026-04-01', 9, Month::current()],
        [true, $person['joined_on'], ...array_values($db->row('SELECT leave_balance, month FROM month_numbers WHERE employee_id = ?', [$person['id']]))]);
    $check('a mistake imports nothing', [ValidationError::class, 3], [$error(static fn () => Employees::import($db, $hr,
        $csv('staff.csv', ['Name,Department,Joining date,Monthly gross', 'Right,HR,01/02/2026,20000', 'Wrong,Nowhere,01/02/2026,20000']))),
        (int) $db->value('SELECT COUNT(*) FROM employees')]);

    $weekOff = static function (string $code) use ($db, $hr, $csv): int {
        Employees::import($db, $hr, $csv('staff.csv', ['Employee ID,Name,Department,Joining date,Monthly gross',
            "$code,Off,HR,01/02/2026,20000"]));
        return $db->value('SELECT week_off FROM employees WHERE code = ?', [$code]);
    };
    $first = $weekOff('T1');
    Settings::save($db, $hr, ['week_off' => 7]);
    $check('the day off is Tuesday unless the settings say otherwise', [2, 7], [$first, $weekOff('T2')]);

    // Work from home for a whole month: June 2026 has 30 days, and as many days off as Sundays:
    // 4 of its 5 Tuesdays.
    $remote = $db->value("SELECT id FROM employees WHERE code = 'T1'");
    $june = static function () use ($db, $remote): array {
        $days = Days::between($db, '2026-06-01', '2026-06-30', $remote)[$remote];
        return [count(array_keys(array_column($days, 'status'), 'WFH', true)), Days::totals($days, Settings::all($db))['paid']];
    };
    Corrections::set($db, $hr, $remote, '2026-06-03', 'A', null, null, 'Was away');
    Holidays::add($db, $hr, [['day' => '2026-06-05', 'name' => 'Test', 'branch' => '']]);
    $check('a whole month of work from home', [24, [24, 58]], [Corrections::setHomeMonth($db, $hr, $remote, '2026-06'), $june()]);
    $check('a second click changes nothing', 0, Corrections::setHomeMonth($db, $hr, $remote, '2026-06'));
    $check('work from home of a month can be removed', [24, 0, 'A'], [Corrections::removeHomeMonth($db, $hr, $remote, '2026-06'),
        $june()[0], $db->value("SELECT status FROM corrections WHERE employee_id = ? AND day = '2026-06-03'", [$remote])]);
    $check('no work from home in the future', 0, Corrections::setHomeMonth($db, $hr, $remote, Month::add(Month::current(), 1)));

    // The branch is optional, and attendance has a branch without a pharmacy.
    $branchOf = static fn (): string => Employees::get($db, $nurse)['branch'];
    Employees::update($db, $hr, $nurse, ['branch' => '']);
    $empty = $branchOf();
    Employees::update($db, $hr, $nurse, ['branch' => 'jasola']);
    $check('an employee can have no branch, or Jasola', ['', 'jasola'], [$empty, $branchOf()]);
    $check('an unknown branch is refused', ValidationError::class,
        $error(static fn () => Employees::update($db, $hr, $nurse, ['branch' => 'delhi'])));
    $check('the pharmacy has no branch Jasola', false, \MedCare\Branches::exists('jasola'));
    Employees::update($db, $hr, $nurse, ['branch' => '']);
    $withoutBranch = array_column(Payroll::slips($db, '2026-01'), null, 'employee_id')[$nurse];
    $withoutBranch['details']['branch'] = '';
    $check('a payslip without a branch', false, str_contains((string) file_get_contents(Files::payslips([$withoutBranch])), 'Branch:'));
    Employees::update($db, $hr, $nurse, ['branch' => 'palwal']);

    // PF and ESIC start in a month
    $deducted = static function (string $from) use ($db, $hr): int {
        Settings::save($db, $hr, ['pf_esi_from' => $from]);
        Payroll::calculate($db, $hr, '2026-02');
        $slips = Payroll::slips($db, '2026-02');
        return array_sum(array_map(static fn (array $slip): int
            => $slip['pf'] + $slip['esi'] + $slip['employer_pf'] + $slip['employer_esi'], $slips));
    };
    $check('no PF and ESIC before their first month', [0, true], [$deducted('2026-03'), $deducted('2026-02') > 0]);

    // PF and ESIC ticks of the salary table
    $slipIn = static fn (int $id): array => array_column(Payroll::slips($db, '2026-02'), null, 'employee_id')[$id];
    Payroll::saveTable($db, $hr, '2026-02', [$accountant => ['has_pf' => 0, 'has_esi' => 0], 9999 => ['has_pf' => 0, 'has_esi' => 0]]);
    $check('unticked PF and ESIC are not deducted', [0, 0, 0, 0, 1], [$slipIn($accountant)['pf'], $slipIn($accountant)['esi'],
        $slipIn($accountant)['employer_pf'], $slipIn($accountant)['employer_esi'], Employees::get($db, $nurse)['has_pf']]);
    Payroll::saveTable($db, $hr, '2026-02', [$accountant => ['has_pf' => 1, 'has_esi' => 1]]);
    $check('ticked PF and ESIC are deducted again', [true, true], [$slipIn($accountant)['pf'] > 0, $slipIn($accountant)['esi'] > 0]);

    // Salary sheet of a month
    $salary = static fn (string ...$rows): string => $csv('salary.csv', ['ORL Hospital', 'Salary of April 2026',
        'SR. NO.,EMPLOYEE NAME,SALARY/MONTH,Baisc,PAYABLE DAYS,DEDUCTION,JUSTIFICATION,FINAL SALARY', ...$rows]);
    $slipOf = static fn (int $id): array => array_column(Payroll::slips($db, '2026-04'), null, 'employee_id')[$id];
    $result = SalaryImport::import($db, $hr, $salary('1,Person ORL001,25000,12000,25.5,1000,Advance,x', '2,Person ORL002,60000,,,,,',
        '3,Stranger,100,,,,,', ',Total,,,,,,'), '2026-04');
    $check('a salary sheet is imported', [2, ['Stranger'], ['Person ORL002'], []], array_values($result));
    $slip = $slipOf($accountant);
    $check('values of the salary sheet', [2_500_000, 51, 1_020_000, 100_000, 'Advance', 2_125_000],
        [$slip['gross'], $slip['paid_halves'], $slip['basic_pay'], $slip['deduction'], $slip['deduction_note'], $slip['earnings']]);
    $check('an imported payslip can be changed', 60, (static function () use ($db, $hr, $slip, $slipOf, $accountant): int {
        Payroll::setManualDays($db, $hr, $slip['id'], 60);
        return $slipOf($accountant)['paid_halves'];
    })());
    SalaryImport::import($db, $hr, $salary('1,Person ORL001,25000,,,,,'), '2026-04');
    $check('empty cells of a salary sheet change nothing', [60, 100_000, 1_200_000], [$slipOf($accountant)['paid_halves'],
        $slipOf($accountant)['deduction'], Employees::salary($db, $accountant, '2026-04')['basic']]);
    foreach (['Person ORL002,60000,,31,,,', 'Person ORL002,abc,,30,,,', 'Person ORL001,25000,,30,,,', 'Person ORL002,60000,70000,30,,,'] as $row) {
        $check("a wrong salary sheet changes nothing: $row", [ValidationError::class, 60, 2_500_000], [$error(static fn ()
            => SalaryImport::import($db, $hr, $salary('1,Person ORL001,20000,,10,,,', "2,$row"), '2026-04')),
            $slipOf($accountant)['paid_halves'], Employees::salary($db, $accountant, '2026-04')['gross']]);
    }
    $full = $csv('salary.csv', ['EMPLOYEE NAME,SALARY/MONTH,DA,WORKING DAY,WO,GH,No.of Worked Day,PAID LEAVE,CURRENT TOTAL OT (IN DAYS),'
        . 'PERVIOUS MONTH OT,OT ADJUSTED,PAYABLE DAYS', 'Person ORL001,25000,150,26,4,0,22.5,1,2,3,1,28.5', 'Person ORL002,60000,,Work From Home,,,,,,,,']);
    $check('a text instead of working days pays the whole month', [['Person ORL002'], 60], [
        SalaryImport::import($db, $hr, $full, '2026-04')['fullMonth'], $slipOf($nurse)['paid_halves']]);
    $days = $slipOf($accountant)['details']['days'];
    $check('days of the salary sheet are on the payslip', [45, 2, 8, 0, 3],
        [$days['worked'], $days['leave'], $days['off'], $days['holidays'], $days['absent']]);
    $before = Payroll::slips($db, '2026-04');
    $again = Files::salaryList($db, '2026-04', 'sheet', '');
    $sheet = Sheet::read($again, ['employeeid', 'payabledays', 'finalsalary']);
    $line = array_combine($sheet->headers, array_values(array_filter($sheet->rows,
        static fn (array $row): bool => $row[1] === 'ORL001'))[0]);
    $check('the salary sheet has the columns of the hospital', [28.5, 4.0, 150.0, 1.5], array_map(floatval(...),
        [$line['PAYABLE DAYS'], $line['OT CARRY FORWARD'], $line['DA'], $line['LWP']]));
    SalaryImport::import($db, $hr, $again, '2026-04');
    $check('a downloaded salary sheet can be imported again', array_column($before, 'net', 'employee_id'),
        array_column(Payroll::slips($db, '2026-04'), 'net', 'employee_id'));
    $check('the salary register is not a salary sheet', ValidationError::class, $error(static fn ()
        => SalaryImport::import($db, $hr, Files::salaryList($db, '2026-04', 'salary', ''), '2026-04')));

    // Leave balances from Excel
    $balances = static fn (string ...$rows): string => $csv('leave.csv', ['Employee ID,Name,Leave balance', ...$rows]);
    $entered = static fn (): int => $db->value("SELECT leave_balance FROM month_numbers WHERE employee_id = ? AND month = '2026-05'", [$remote]);
    $check('leave balances of known employees', [1, 15],
        [LeaveRegister::importBalances($db, $hr, $balances('t1,Off,7.5', 'T2,Off,'), '2026-05'), $entered()]);
    // T1 joined in February, so leave is added from August on.
    $check('later leave is added to an imported balance', [15, 15, 18],
        array_values(array_slice(Leaves::balances($db, Employees::get($db, $remote), '2026-08'), -3)));
    foreach (['Nobody,X,2', 'T1,Off,2.3', 'T2,Off,1'] as $row) {
        $check("a wrong list of leave balances changes nothing: $row", [ValidationError::class, 15], [$error(static fn ()
            => LeaveRegister::importBalances($db, $hr, $balances('T1,Off,1', $row, 'T2,Off,1', 'T2,Off,1'), '2026-05')), $entered()]);
    }

    // Only one admin may be left, and secrets stay out of the audit log.
    $check('the last admin cannot be switched off', ValidationError::class,
        $error(static fn () => Accounts::updateAdmin($db, $hr, 1, false, '')));
    Employees::update($db, $hr, $nurse, ['bank_account' => '123456789012']);
    $check('bank account and passwords are not in the audit log', 0, (int) $db->value(
        "SELECT COUNT(*) FROM audit_log WHERE new_value LIKE '%123456789012%' OR new_value LIKE '%\$2y\$%'"));
    AttendanceStore::backUpDaily($db);
    $backup = glob("$folder/attendance/backups/*-daily.db");
    $copy = new Db($backup[0]);
    $check('daily backup', [true, 5], [$copy->isHealthy(), (int) $copy->value('SELECT COUNT(*) FROM employees')]);
    unset($copy);
    $check('today is not a problem', true, is_array(Days::between($db, Clock::today(), Clock::today())));
})();
