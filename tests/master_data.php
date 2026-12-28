<?php
/** Numbers of a month, leave register, departments and master data. Loaded by run.php after attendance.php. */
declare(strict_types=1);

use Attendance\Personal;
use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\LeaveRegister;
use Attendance\Services\Leaves;
use Attendance\Services\MasterData;
use Attendance\Services\MonthNumbers;
use Attendance\Services\Payroll;
use Attendance\Services\SalaryImport;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Store as AttendanceStore;
use MedCare\Actor;
use MedCare\BadValue;
use MedCare\NotFoundError;
use MedCare\Spreadsheet\Sheet;
use MedCare\ValidationError;

(static function () use ($check, $error, $folder): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');
    $csv = static function (string $name, array $lines) use ($folder): string {
        file_put_contents("$folder/$name", implode("\r\n", $lines));
        return "$folder/$name";
    };

    // Departments
    $records = Shifts::addDepartment($db, $hr, 'Records');
    $check('a department exists once', ValidationError::class, $error(static fn () => Shifts::addDepartment($db, $hr, 'records')));
    Shifts::renameDepartment($db, $hr, $records, 'Medical records');
    $check('a new name of a department', ['Medical records', $records], [Shifts::departments($db)[$records],
        Shifts::departmentId($db, $hr, 'medical RECORDS')]);
    $check('two departments cannot get the same name', ValidationError::class,
        $error(static fn () => Shifts::renameDepartment($db, $hr, $records, 'Nursing')));
    $create = static fn (string $code, array $values = []): int => Employees::create($db, $hr, $values + ['code' => $code,
        'name' => "Person $code", 'department_id' => $records, 'joined_on' => '2025-01-10', 'week_off' => 0], 3_100_000, null);
    [$first, $second] = [$create('W1'), $create('W2')];
    $empty = Shifts::addDepartment($db, $hr, 'Unused');
    Shifts::save($db, $hr, null, ['department_id' => $empty, 'name' => 'Day', 'starts_at' => '09:00', 'ends_at' => '17:00']);
    $check('only a department without employees can be deleted', [ValidationError::class, 'none', false], [
        $error(static fn () => Shifts::deleteDepartment($db, $hr, $records)),
        $error(static fn () => Shifts::deleteDepartment($db, $hr, $empty)), isset(Shifts::departments($db)[$empty])]);

    // Days off as a number. March 2026 has 31 days, and both came on its 22 days from Monday to Friday.
    for ($day = 2; $day <= 31; $day++) {
        $date = sprintf('2026-03-%02d', $day);
        if ((int) date('N', strtotime($date)) <= 5) {
            Corrections::set($db, $hr, $first, $date, 'P', null, null, 'Test');
            Corrections::set($db, $hr, $second, $date, 'P', null, null, 'Test');
        }
    }
    $total = static fn (int $id): array => Days::monthTotals($db, '2026-03',
        Days::between($db, '2026-03-01', '2026-03-31', $id), Settings::all($db))[$id];
    foreach ([0 => 'Sunday', Days::ANY_WEEK_DAY => 'any day'] as $weekOff => $name) {
        $offs = static function (?int $number) use ($db, $hr, $first, $weekOff, $total): array {
            Employees::update($db, $hr, $first, ['monthly_offs' => $number, 'week_off' => $weekOff]);
            $month = $total($first);
            return [$month['off'], $month['counted_off'], $month['paid']];
        };
        $check("monthly off: the 5 Sundays, none, 2, 4 and 12, $name",
            [[10, 10, 54], [0, 0, 44], [4, 4, 48], [8, 8, 52], [24, 18, 62]], array_map($offs, [null, 0, 2, 4, 12]));
    }
    Employees::update($db, $hr, $first, ['monthly_offs' => null, 'week_off' => 0]);
    $person = static fn (?int $number, string $joined = '2025-01-10', ?string $left = null): array
        => ['monthly_offs' => $number, 'joined_on' => $joined, 'left_on' => $left];
    $check('monthly off of December 2026, of somebody who joined on the 14th, and of somebody who left on the 5th', [4, 2, 2, 0],
        [Days::monthlyOffs($person(null), '2026-12'), Days::monthlyOffs($person(null, '2026-12-14'), '2026-12'),
            Days::monthlyOffs($person(4, '2026-12-14'), '2026-12'), Days::monthlyOffs($person(null, left: '2026-12-05'), '2026-12')]);
    $enter = static function (?int $off, ?int $leave = null) use ($db, $hr, $first, $total): array {
        MonthNumbers::set($db, $hr, $first, '2026-03', ['days_off' => $off, 'undated_leave' => $leave]);
        return array_intersect_key($total($first), ['off' => 1, 'leave' => 1, 'absent' => 1, 'paid' => 1, 'extra_halves' => 1]);
    };
    $numbers = static fn (int $paid, int $leave, int $absent, int $off, int $extra = 0): array
        => ['paid' => $paid, 'leave' => $leave, 'absent' => $absent, 'off' => $off, 'extra_halves' => $extra];
    $check('six days off instead of four', $numbers(56, 0, 6, 12), $enter(12));
    $check('no days off in a month', $numbers(44, 0, 18, 0), $enter(0));
    $check('more days than the month are not paid', $numbers(62, 0, 0, 20), $enter(20));
    $check('leave without dates is paid', $numbers(56, 2, 6, 10), $enter(null, 2));
    Corrections::set($db, $hr, $first, '2026-03-08', 'P', null, null, 'Test');
    $check('work on a day off replaces an absence first', [$numbers(56, 0, 6, 10), $numbers(62, 0, 0, 18, 2)], [$enter(10), $enter(18)]);
    $check('without the numbers the monthly off counts again', $numbers(56, 0, 6, 10), $enter(null));
    $check('empty numbers are not stored', 0, (int) $db->value('SELECT COUNT(*) FROM month_numbers WHERE employee_id = ?', [$first]));
    foreach (['too many' => ['2026-03', 64], 'negative' => ['2026-03', -1], 'before joining' => ['2024-12', 8]] as $name => [$month, $off]) {
        $check("days off are refused: $name", ValidationError::class,
            $error(static fn () => MonthNumbers::set($db, $hr, $first, $month, ['days_off' => $off])));
    }

    // Days off of the salary table, with paid days from a salary sheet
    $slips = static fn (): array => array_column(Payroll::slips($db, '2026-03'), null, 'employee_id');
    SalaryImport::import($db, $hr, $csv('march.csv', ['Employee ID,SALARY/MONTH,WORKING DAY,WO,GH,No.of Worked Day,PAID LEAVE,OT ADJUSTED,PAYABLE DAYS',
        'W1,31000,99,4,0,20,1,2,27', 'W2,31000,27,4,0,20,1,2,25']), '2026-03');
    $table = static fn (?int $off): array => Payroll::saveTable($db, $hr, '2026-03', [], [$first => $off, $second => $off, 9999 => 2]);
    $check('days that are the sum of the sheet follow the days off, others stay', [['Person W2'], 56, 50],
        [$table(10), $slips()[$first]['paid_halves'], $slips()[$second]['paid_halves']]);
    $check('and follow them back to the monthly off', [56, 10], (static function () use ($table, $slips, $first): array {
        $table(null);
        return [$slips()[$first]['paid_halves'], $slips()[$first]['details']['days']['off']];
    })());
    $row = static function (string $list, string $code) use ($db): array {
        $sheet = Sheet::read(Files::salaryList($db, '2026-03', $list, ''), ['employeeid', 'paiddays', 'payabledays']);
        $id = array_search('Employee ID', $sheet->headers, true);
        return array_combine($sheet->headers, array_values(array_filter($sheet->rows, static fn (array $row): bool => $row[$id] === $code))[0]);
    };
    $check('days of the salary register', ['31', '20', '5', '0', '1', '2', '3', '28'], array_map(strval(...),
        array_values(array_slice($row('salary', 'W1'), 5, 8))));
    $check('working days of the salary sheet', '26', (string) $row('sheet', 'W1')['WORKING DAY']);
    $check('holidays of a month', ['Holidays in March 2026: none', 'Holidays in January 2026: 26-Jan-2026 Republic Day'],
        [Files::holidayText($db, '2026-03'), Files::holidayText($db, '2026-01', 'palwal')]);

    // Leave register: 1.5 days per month from July 2025 on
    $person = static fn (int $id = 0): array => Employees::get($db, $id ?: $first);
    $year = static fn (int $year, int $id = 0): array => array_column(array_map(static fn (array $row): array
        => ['id' => $row['employee']['id']] + $row, LeaveRegister::year($db, $year)), null, 'id')[$id ?: $first];
    $row = $year(2025);
    $check('leave of a year', [0, 3, 18, 18, 0, 18], [$row['months'][6]['has'], $row['months'][7]['has'], $row['months'][12]['has'],
        $row['total'], $row['taken'], $row['left']]);
    LeaveRegister::saveMonth($db, $hr, '2025-08', [$first => ['has' => 11, 'taken' => 3]]);
    $row = $year(2025);
    $check('an entered balance counts from its month on', [3, 11, 11, true, false, 23, 3, 20], [$row['months'][7]['has'], $row['months'][8]['has'],
        $row['months'][9]['has'], $row['months'][8]['is_entered'], $row['months'][9]['is_entered'], $row['total'], $row['taken'], $row['left']]);
    Leaves::request($db, $hr, $first, ['kind' => 'PAID', 'from_day' => '2025-10-07', 'to_day' => '2025-10-07', 'half_day' => false,
        'reason' => 'Ill'], true);
    $october = static fn (?int $taken): array => LeaveRegister::saveMonth($db, $hr, '2025-10', [$first => ['taken' => $taken]]);
    $check('less leave than the approved requests is refused', [ValidationError::class, 5, 2], [$error(static fn () => $october(1)),
        (static fn () => [$october(5), Leaves::taken($db, $first)['2025-10']][1])(), (static fn () => [$october(null), Leaves::taken($db, $first)['2025-10']][1])()]);

    // The register of the hospital in Excel
    $register = static fn (string ...$rows): string => $csv('register.csv', ['Name,DOJ,Jan,Taken,Fab,Taken,March,Taken,April,Taken,No.Total', ...$rows]);
    $import = static fn (string $file, int $year = 2026): array => LeaveRegister::import($db, $hr, $file, $year);
    $result = $import($register('Mr. Person W1,2025-01-10,1.5,1,2,0,3.5,2,-1.5,,', 'Person W2,2025-01-10,1.5,,3,,4.5,2,,,', 'Stranger,,1,,,,,,,,'));
    $check('unknown names are left out, and paid days set by hand stay', [2, ['Stranger'], 1, true], [$result['count'], $result['unknown'],
        count($result['notes']), str_contains($result['notes'][0], 'set by hand and stay as they are: Person W2')]);
    $row = $year(2026);
    $check('values of the register', [[3, 2], [4, 0], [7, 4], [-3, 0], [0, 0]], array_map(
        static fn (array $month): array => [$month['has'], $month['taken']], array_slice($row['months'], 0, 5)));
    $check('only balances that differ from the rules are entered', [false, false, false, true, false],
        array_column(array_slice($row['months'], 0, 5), 'is_entered'));
    $check('the leave of the register is paid in the salary', [58, 4],
        [$slips()[$first]['paid_halves'], $slips()[$first]['details']['days']['leave']]);
    $before = LeaveRegister::year($db, 2026);
    $export = Files::leaveRegister(2026, $before);
    $check('a downloaded register can be imported again', [count($before), [], []], array_values($import($export)));
    $check('and changes nothing', $before, LeaveRegister::year($db, 2026));
    foreach (['twice' => ['Person W1,,1,,,,,,,,', 'Person W1,,2,,,,,,,,'], 'no half days' => ['Person W1,,1.3,,,,,,,,']] as $name => $rows) {
        $check("a wrong register changes nothing: $name", [ValidationError::class, $before],
            [$error(static fn () => $import($register(...$rows))), LeaveRegister::year($db, 2026)]);
    }
    Payroll::finalize($db, $hr, '2026-03');
    $result = $import($register('Person W1,,,,,,9,5,,,'));
    $check('leave taken in a final month stays, but the balance can change', [18, 4, true], [$year(2026)['months'][3]['has'],
        $year(2026)['months'][3]['taken'], str_contains($result['notes'][0], 'the salary is final')]);
    $check('days off of a final month stay', ValidationError::class, $error(static fn () => $table(4)));
    Payroll::reopen($db, $hr, '2026-03', 'Test');

    // Parsers of the personal data
    $parse = static function (callable $parser, mixed $value): string {
        try {
            return $parser($value);
        } catch (BadValue) {
            return 'wrong';
        }
    };
    $check('PAN and Aadhaar', ['ABCDE1234F', 'wrong', '123412341234', 'XXXXXXXX1234', 'wrong'], [$parse(Personal::pan(...), 'abcde 1234 f'),
        $parse(Personal::pan(...), 'ABCD1234F'), $parse(Personal::aadhaar(...), '1234 1234 1234'), $parse(Personal::aadhaar(...), 'xxxx-xxxx-1234'),
        $parse(Personal::aadhaar(...), 12341234123)]);
    $check('a bank account that Excel has cut off is refused', ['123456789012', '00123456789012345', 'wrong'], [
        $parse(Personal::bankAccount(...), 123456789012), $parse(Personal::bankAccount(...), '00123456789012345'),
        $parse(Personal::bankAccount(...), 1234567890123456000)]);
    $check('PIN, IFSC, e-mail, gender and birthday', ['121102', 'wrong', 'SBIN0001234', 'wrong', 'wrong', 'Female', 'wrong', '1990-05-04', 'wrong'], [
        $parse(Personal::pin(...), '121 102'), $parse(Personal::pin(...), '021102'), $parse(Personal::ifsc(...), 'sbin0001234'),
        $parse(Personal::ifsc(...), 'SBIN1001234'), $parse(Personal::email(...), 'a@b'), $parse(Personal::gender(...), 'F'),
        $parse(Personal::gender(...), 'x'), $parse(Personal::birthday(...), '04/05/1990'), $parse(Personal::birthday(...), '04/05/2025')]);

    // Master data with the headings of the hospital
    $head = 'SR. NO.,EMP Id,EMPLOYEE NAME,Gender,,DOJ,DEPARTMENT,DESIGNATION,PAYROLL STATUS,UNIT,PAN CARD,ADHAR CARD,phone no,DOB,E-Mail Id,'
        . "Permanent Adress,PIN,Curent Addres,PIN,FATHER'S NAME,Spouse Name,Bank Name,ACCOUNT NUMBER,IFSC CODE,SALARY/MONTH,DOL,STATUS,Assets,Remarks";
    $line = static function (array $values) use ($head): string {
        $cells = [];
        foreach (explode(',', $head) as $index => $label) {
            $cells[] = $values[$index === 18 ? 'PIN2' : $label] ?? '';
        }
        return implode(',', $cells);
    };
    $master = static fn (array $rows, bool $addsDepartments = true, bool $takesCodes = false): array => MasterData::import($db, $hr,
        $csv('master.csv', [$head, ...array_map($line, $rows)]), '2026-05', $addsDepartments, $takesCodes);
    $named = static fn (string $name): ?array => $db->row('SELECT * FROM employees WHERE name = ?', [$name]);
    $result = $master([
        ['EMP Id' => 'w1', 'EMPLOYEE NAME' => 'Person W1', 'Gender' => 'M', 'PAN CARD' => 'ABCDE1234F', 'ADHAR CARD' => '1234 1234 1234',
            'DOB' => '04/05/1990', 'Permanent Adress' => 'Village road', 'PIN' => '121102', 'Curent Addres' => 'Sector 2', 'PIN2' => '110019',
            'UNIT' => 'Palwal unit', 'SALARY/MONTH' => '36000', 'Assets' => 'Laptop'],
        ['EMPLOYEE NAME' => 'mr person w2', 'PAN CARD' => 'ABCDE1234F', 'ADHAR CARD' => '12341234', 'UNIT' => 'Delhi', 'phone no' => '9876543210', 'STATUS' => 'Left'],
        ['EMP Id' => 'N7', 'EMPLOYEE NAME' => 'Newcomer', 'DOJ' => '01/04/2026', 'DEPARTMENT' => 'Physiotherapy', 'SALARY/MONTH' => '20000',
            'DOL' => '01/03/2026'],
        ['EMPLOYEE NAME' => 'Unpaid Trainee', 'DOJ' => '01/04/2026', 'DEPARTMENT' => 'medical records']]);
    $check('employees are found by ID or name, and new ones are added', [['Newcomer', 'Unpaid Trainee'], ['Person W1', 'mr person w2'], 0],
        [$result['added'], $result['changed'], $result['same']]);
    $check('wrong values are left out and listed', [[3, 'AADHAAR CARD'], [3, 'PAN CARD'], [3, 'STATUS'], [3, 'UNIT'], [4, 'DOL'], [5, 'SALARY/MONTH']],
        (static function (array $found): array {
            sort($found);
            return $found;
        })(array_map(static fn (array $problem): array => [$problem['line'], $problem['column']], $result['problems'])));
    $check('numbers in the list of problems are masked', [], array_filter($result['problems'],
        static fn (array $problem): bool => str_contains($problem['message'], 'ABCDE1234F') || str_contains($problem['message'], '12341234')));
    $row = $person();
    $check('values of the master data', ['Male', 'ABCDE1234F', '123412341234', '1990-05-04', '121102', '110019', 'palwal', 'Laptop', 'Medical records'],
        array_map(static fn (string $key): mixed => $row[$key], ['gender', 'pan', 'aadhaar', 'born_on', 'permanent_pin', 'current_pin', 'branch',
            'assets', 'department']));
    $check('a new salary counts from its month on, with the same share of basic', [[3_100_000, 1_550_000], [3_600_000, 1_800_000]], array_map(
        static fn (string $month): array => array_values(array_intersect_key(Employees::salary($db, $first, $month), ['gross' => 1, 'basic' => 1])),
        ['2026-04', '2026-05']));
    $check('a new department, and an employee without a salary', [true, null, 2_000_000], [in_array('Physiotherapy', Shifts::departments($db), true),
        Employees::salary($db, $named('Unpaid Trainee')['id'], '2026-05'), Employees::salary($db, $named('Newcomer')['id'], '2026-05')['gross']]);
    $check('empty cells change nothing', [['added' => [], 'changed' => [], 'same' => 1, 'problems' => []], $row],
        [$master([['EMP Id' => 'W1', 'EMPLOYEE NAME' => 'Person W1']]), $person()]);
    $export = Files::masterData($db->all(...Employees::search('', '', 0, 'all')));
    $check('a downloaded master data sheet can be imported again', [[], [], 0], (static function () use ($db, $hr, $export): array {
        $result = MasterData::import($db, $hr, $export, '2026-05', false, false);
        return [$result['added'], $result['changed'], count(array_filter($result['problems'], static fn (array $problem): bool => $problem['column'] !== 'STATUS'))];
    })());

    // Rows that could belong to somebody else import nothing.
    $create('W3', ['name' => 'Rakesh Kumar']);
    $create('W4', ['name' => 'Sunita Devi']);
    $count = (int) $db->value('SELECT COUNT(*) FROM employees');
    foreach (['the ID of somebody else' => ['EMP Id' => 'W4', 'EMPLOYEE NAME' => 'Rakesh Kumar'],
        'a new ID for a known name' => ['EMP Id' => 'X9', 'EMPLOYEE NAME' => 'Rakesh Kumar'],
        'almost the same name' => ['EMPLOYEE NAME' => 'Rakesh Kumaar', 'DOJ' => '01/04/2026', 'DEPARTMENT' => 'HR'],
        'an unknown ID without a name' => ['EMP Id' => 'X9'],
        'a new employee without a date' => ['EMPLOYEE NAME' => 'Somebody', 'DEPARTMENT' => 'HR']] as $name => $values) {
        $check("nothing is imported with $name", [ValidationError::class, 'Male', $count], [$error(static fn () => $master([
            ['EMP Id' => 'W1', 'EMPLOYEE NAME' => 'Person W1', 'Gender' => 'F'], $values])), $person()['gender'],
            (int) $db->value('SELECT COUNT(*) FROM employees')]);
    }
    $check('a new employee needs a known department unless new ones are added', ValidationError::class, $error(static fn () => $master([
        ['EMPLOYEE NAME' => 'Somebody', 'DOJ' => '01/04/2026', 'DEPARTMENT' => 'Nowhere']], false)));
    $check('one person in two rows is refused', ValidationError::class, $error(static fn () => $master([
        ['EMP Id' => 'W3'], ['EMPLOYEE NAME' => 'Rakesh Kumar']])));

    // Employee IDs of the file
    $result = $master([['EMP Id' => 'W4', 'EMPLOYEE NAME' => 'Rakesh Kumar'], ['EMP Id' => 'W3', 'EMPLOYEE NAME' => 'Sunita Devi']], true, true);
    $check('two employees can swap their IDs', [2, 'W4', 'W3'],
        [count($result['changed']), $named('Rakesh Kumar')['code'], $named('Sunita Devi')['code']]);
    $check('an ID that is in use is refused', [ValidationError::class, 'W4'], [$error(static fn () => $master([
        ['EMP Id' => 'W1', 'EMPLOYEE NAME' => 'Rakesh Kumar']], true, true)), $named('Rakesh Kumar')['code']]);

    // PAN and Aadhaar belong to one person, and stay out of the audit log.
    $check('a PAN is used once', ValidationError::class, $error(static fn () => Employees::update($db, $hr, $second, ['pan' => 'ABCDE1234F'])));
    Employees::update($db, $hr, $first, ['left_on' => '2026-06-30']);
    $check('somebody who came back can have the same PAN', 'none', $error(static fn () => Employees::update($db, $hr, $second, ['pan' => 'ABCDE1234F'])));
    $check('PAN and Aadhaar are not in the audit log', 0, (int) $db->value(
        "SELECT COUNT(*) FROM audit_log WHERE new_value LIKE '%ABCDE1234F%' OR new_value LIKE '%123412341234%' OR old_value LIKE '%ABCDE1234F%'"));
    $check('an unknown employee', NotFoundError::class, $error(static fn () => MonthNumbers::set($db, $hr, 9999, '2026-03', ['days_off' => 2])));
})();
