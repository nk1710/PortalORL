<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use MedCare\Actor;
use MedCare\AppError;
use MedCare\BadValue;
use Attendance\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Spreadsheet\Sheet;
use MedCare\Units;
use MedCare\Validation;
use MedCare\ValidationError;

/** Employees and their salaries. */
final class Employees
{
    public const WEEK_OFF = [7 => 'Any one day of the week', 0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday',
        3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'];
    public const GENDERS = ['' => 'Not entered', 'Female' => 'Female', 'Male' => 'Male', 'Other' => 'Other'];
    public const EMPLOYMENT = ['FULL' => 'Full time', 'PART' => 'Part time'];
    /** Agreed minutes per day of somebody who works part time. A normal working day has 8 hours. */
    private const PART_TIME_MINUTES = [60, 479];
    /** Values of a new employee */
    public const BLANK = ['code' => '', 'device_code' => '', 'name' => '', 'branch' => '', 'department_id' => 0,
        'designation' => '', 'employment' => 'FULL', 'daily_minutes' => null, 'shift_id' => null,
        'week_off' => Days::ANY_WEEK_DAY, 'monthly_offs' => null, 'joined_on' => '', 'left_on' => null, 'payroll_status' => '', 'gender' => '', 'born_on' => null, 'father_name' => '',
        'spouse_name' => '', 'phone' => '', 'email' => '', 'permanent_address' => '', 'permanent_pin' => '',
        'current_address' => '', 'current_pin' => '', 'pan' => '', 'aadhaar' => '', 'has_pf' => 1, 'has_esi' => 1,
        'uan' => '', 'esi_no' => '', 'bank_name' => '', 'bank_account' => '', 'bank_ifsc' => '', 'assets' => '',
        'remarks' => '', 'login_active' => 1];
    public const CODE_PATTERN = '~^[A-Za-z0-9/_-]{1,20}$~D';
    /** Only shown to admins; the audit log keeps the last digits. */
    private const SECRET = ['bank_account', 'pan', 'aadhaar'];
    /** Columns of the staff list in Excel: key => [heading, other accepted headings]. */
    public const COLUMNS = [
        'code' => ['Employee ID', 'empid', 'empcode', 'employeecode'],
        'device_code' => ['Biometric ID', 'biometriccode', 'deviceid', 'enrollno', 'machineid'],
        'name' => ['Name', 'employeename', 'fullname'],
        'branch' => ['Branch', 'location'],
        'department' => ['Department', 'dept'],
        'designation' => ['Designation', 'post'],
        'joined_on' => ['Joining date', 'dateofjoining', 'doj', 'joinedon'],
        'gross' => ['Monthly gross', 'gross', 'grosssalary', 'salary', 'monthlysalary'],
        'basic' => ['Basic', 'basicsalary'],
        'week_off' => ['Week off', 'weeklyoff', 'dayoff'],
        'phone' => ['Mobile', 'phone', 'mobileno', 'phoneno'],
        'has_pf' => ['PF (yes/no)', 'pf'],
        'has_esi' => ['ESIC (yes/no)', 'esic', 'esi'],
        'uan' => ['UAN', 'uanno', 'uannumber'],
        'esi_no' => ['ESIC number', 'esicno', 'esino'],
        'bank_account' => ['Bank account', 'accountno', 'accountnumber', 'bankaccountno'],
        'bank_ifsc' => ['IFSC', 'ifsccode'],
        'leave_balance' => ['Leave balance', 'leavebalance'],
    ];

    public static function get(Db $db, int $id): array
    {
        return $db->row('SELECT e.*, d.name AS department FROM employees e JOIN departments d ON d.id = e.department_id '
            . 'WHERE e.id = ?', [$id]) ?? throw new NotFoundError('Employee not found.');
    }

    /** Returns SQL and parameters. $status is "active", "left" or "all". */
    public static function search(string $text, string $branch, int $departmentId, string $status): array
    {
        $sql = 'SELECT e.*, d.name AS department, (SELECT gross FROM salaries s WHERE s.employee_id = e.id '
            . 'AND s.from_month <= ? ORDER BY s.from_month DESC LIMIT 1) AS gross '
            . 'FROM employees e JOIN departments d ON d.id = e.department_id WHERE 1';
        $params = [Month::current()];
        if ($text !== '') {
            $sql .= " AND (e.name LIKE ? ESCAPE '\\' OR e.code LIKE ? ESCAPE '\\' OR e.device_code = ?)";
            array_push($params, Db::like($text), Db::like($text), $text);
        }
        if ($branch !== '') {
            $sql .= ' AND e.branch = ?';
            $params[] = $branch;
        }
        if ($departmentId) {
            $sql .= ' AND e.department_id = ?';
            $params[] = $departmentId;
        }
        if ($status !== 'all') {
            $sql .= $status === 'left' ? ' AND e.left_on < ?' : ' AND (e.left_on IS NULL OR e.left_on >= ?)';
            $params[] = Clock::today();
        }
        return ["$sql ORDER BY e.name COLLATE NOCASE, e.id", $params];
    }

    /** A name for comparing, without "Mr" or "Ms". "Dr" stays, because it can tell two people apart. */
    public static function nameKey(string $name): string
    {
        $short = (string) preg_replace('/^\s*(mrs?|ms|miss|smt|shri)(\.\s*|\s+)/iu', '', $name);
        return Sheet::simplify($short) ?: mb_strtolower(Validation::squash($short));
    }

    /** The first name in small letters: "rahul" for "Mr. Rahul Singh". Initials, "Dr" and "Md" are left out. */
    public static function firstName(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_diff($words, ['mr', 'mrs', 'ms', 'miss', 'smt', 'shri', 'dr']));
        $long = array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) > 2));
        return $long[0] ?? $words[0] ?? 'employee';
    }

    /** "4 in a month", or that it follows the Sundays. */
    public static function monthlyOffLabel(array $employee): string
    {
        return $employee['monthly_offs'] === null ? 'As many as the month has Sundays' : "{$employee['monthly_offs']} in a month";
    }

    /** Parses hours per day such as "4", "4.5" or "4:30" into minutes. */
    public static function parseHours(mixed $value): int
    {
        $text = Validation::trim(Validation::string($value));
        $minutes = preg_match('/^([0-9]{1,2}):([0-5][0-9])$/D', $text, $part) ? $part[1] * 60 + $part[2]
            : (int) round(Validation::rate(str_replace(',', '.', $text)) * 0.6);
        [$least, $most] = self::PART_TIME_MINUTES;
        return $minutes >= $least && $minutes <= $most ? $minutes
            : throw new BadValue('must be at least 1 and less than 8, because 8 hours a day are full time');
    }

    /** "Full time", or "Part time, 4.5 hours a day". Payslips from before this was entered have nothing. */
    public static function employmentLabel(array $values): string
    {
        $label = self::EMPLOYMENT[$values['employment'] ?? ''] ?? '';
        return empty($values['daily_minutes']) ? $label : "$label, " . round($values['daily_minutes'] / 60, 2) . ' hours a day';
    }

    /** The next free number behind the usual letters, such as ORL014. */
    public static function nextCode(Db $db): string
    {
        $prefix = (string) Settings::all($db)['employee_prefix'];
        $highest = 0;
        foreach ($db->all('SELECT code FROM employees') as $row) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '([0-9]{1,9})$/iD', $row['code'], $part)) {
                $highest = max($highest, (int) $part[1]);
            }
        }
        return $prefix . sprintf('%03d', $highest + 1);
    }

    /**
     * Name of another working employee with the same PAN or Aadhaar number.
     * Somebody who left and came back can have an old entry with the same numbers.
     */
    public static function ownerOf(Db $db, string $key, string $value, ?int $id): ?string
    {
        return $db->value('SELECT name FROM employees WHERE ' . ($key === 'pan' ? 'pan' : 'aadhaar') . ' = ? AND id <> ? '
            . 'AND (left_on IS NULL OR left_on >= ?)', [$value, $id ?? 0, Clock::today()]);
    }

    private static function check(Db $db, ?int $id, array $values): void
    {
        $errors = [];
        if (!preg_match(self::CODE_PATTERN, $values['code'])) {
            $errors[] = 'The employee ID can have letters, digits, "-", "_" and "/", and at most 20 characters.';
        }
        if ($db->row('SELECT 1 FROM employees WHERE code = ? AND id <> ?', [$values['code'], $id ?? 0])) {
            $errors[] = "The employee ID '{$values['code']}' is already in use.";
        }
        if ($values['device_code'] !== '' && $db->row('SELECT 1 FROM employees WHERE device_code = ? COLLATE NOCASE AND id <> ?',
                [$values['device_code'], $id ?? 0])) {
            $errors[] = "The biometric ID '{$values['device_code']}' belongs to another employee.";
        }
        if ($values['branch'] !== '' && !Branches::exists($values['branch'])) {
            $errors[] = 'This branch does not exist.';
        }
        if (!isset(Shifts::departments($db)[$values['department_id']])) {
            $errors[] = 'Please choose a department.';
        } elseif ($values['shift_id'] !== null
                && (Shifts::all($db)[$values['shift_id']]['department_id'] ?? 0) !== $values['department_id']) {
            $errors[] = 'The usual shift does not belong to this department.';
        }
        if (!isset(self::EMPLOYMENT[$values['employment']])
                || ($values['employment'] === 'PART') !== ($values['daily_minutes'] !== null)) {
            $errors[] = 'Please enter the agreed hours per day of somebody who works part time.';
        }
        if ($values['left_on'] !== null && $values['left_on'] < $values['joined_on']) {
            $errors[] = 'The last working day is before the joining date.';
        }
        foreach (['pan' => 'PAN', 'aadhaar' => 'Aadhaar number'] as $key => $label) {
            $other = $values[$key] === '' ? null : self::ownerOf($db, $key, $values[$key], $id);
            if ($other !== null) {
                $errors[] = "The $label belongs to $other already.";
            }
        }
        if ($errors) {
            throw new ValidationError($errors);
        }
    }

    /**
     * @param int|null $gross null when the salary is entered later
     * @param int|null $basic null takes the usual share of the gross salary
     */
    public static function create(Db $db, Actor $actor, array $values, ?int $gross, ?int $basic): int
    {
        $values = array_intersect_key($values, self::BLANK) + self::BLANK;
        return $db->transaction(static function () use ($db, $actor, $values, $gross, $basic): int {
            self::check($db, null, $values);
            $id = $db->insert('employees', $values + ['created_at' => Clock::timestamp()]);
            Audit::record($db, $actor, 'CREATE', 'employee', $values['code'], new: self::forAudit($values));
            if ($gross !== null) {
                self::setSalary($db, $actor, $id, substr($values['joined_on'], 0, 7), $gross, $basic);
            }
            return $id;
        });
    }

    public static function update(Db $db, Actor $actor, int $id, array $values): void
    {
        $values = array_intersect_key($values, self::BLANK);
        $db->transaction(static function () use ($db, $actor, $id, $values): void {
            $old = array_intersect_key(self::get($db, $id), self::BLANK);
            self::check($db, $id, $values + $old);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool => $old[$key] !== $value,
                ARRAY_FILTER_USE_BOTH);
            if ($changed) {
                $db->update('employees', $id, $changed);
                Audit::record($db, $actor, 'UPDATE', 'employee', $old['code'],
                    self::forAudit(array_intersect_key($old, $changed)), self::forAudit($changed));
            }
        });
    }

    private static function forAudit(array $values): array
    {
        foreach (self::SECRET as $key) {
            if (!empty($values[$key])) {
                $values[$key] = '…' . substr($values[$key], -4);
            }
        }
        return array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    // --- Salary -------------------------------------------------------------------

    /** @return list<array> newest first */
    public static function salaries(Db $db, int $id): array
    {
        return $db->all('SELECT * FROM salaries WHERE employee_id = ? ORDER BY from_month DESC', [$id]);
    }

    /** The salary that is valid in a month, or null before the first one. */
    public static function salary(Db $db, int $id, string $month): ?array
    {
        return $db->row('SELECT * FROM salaries WHERE employee_id = ? AND from_month <= ? ORDER BY from_month DESC LIMIT 1',
            [$id, $month]);
    }

    public static function setSalary(Db $db, Actor $actor, int $id, string $month, int $gross, ?int $basic): void
    {
        $basic ??= Units::roundToRupee(Units::divideHalfUp($gross * Settings::all($db)['basic_rate'], Units::RATE_SCALE));
        if ($basic <= 0 || $basic > $gross) {
            throw new ValidationError('The basic salary must be more than zero and at most the gross salary.');
        }
        $db->transaction(static function () use ($db, $actor, $id, $month, $gross, $basic): void {
            $employee = self::get($db, $id);
            if ($db->row("SELECT 1 FROM payslips p JOIN pay_months m ON m.month = p.month WHERE p.employee_id = ? "
                . "AND p.month >= ? AND m.status = 'FINAL'", [$id, $month])) {
                throw new ValidationError('The salary of ' . Month::name($month) . ' or a later month is already final. '
                    . 'Please choose a later month.');
            }
            $old = $db->row('SELECT gross, basic FROM salaries WHERE employee_id = ? AND from_month = ?', [$id, $month]);
            $db->run('INSERT OR REPLACE INTO salaries (employee_id, from_month, gross, basic) VALUES (?, ?, ?, ?)',
                [$id, $month, $gross, $basic]);
            Audit::record($db, $actor, 'SALARY', 'employee', $employee['code'], $old,
                ['from_month' => $month, 'gross' => $gross, 'basic' => $basic]);
        });
    }

    /** Sets a new monthly gross from a month on. The basic salary keeps its share of the gross. */
    public static function changeGross(Db $db, Actor $actor, int $id, string $month, int $gross): void
    {
        $old = self::salary($db, $id, $month);
        if ($old === null || $old['gross'] !== $gross) {
            self::setSalary($db, $actor, $id, $month, $gross, $old === null ? null
                : Units::roundToRupee(Units::divideHalfUp($old['basic'] * $gross, $old['gross'])));
        }
    }

    // --- Staff list from Excel ------------------------------------------------------

    /** Adds all employees of the file, or none when a row has a mistake. Known employee IDs are skipped. */
    public static function import(Db $db, Actor $actor, string $file): string
    {
        $accepted = array_map(static fn (array $names): array => [Sheet::simplify($names[0]), ...array_slice($names, 1)],
            self::COLUMNS);
        $sheet = Sheet::read($file, array_merge(...array_values($accepted)));
        $columns = array_map(static fn (array $names): ?int => Columns::find($sheet, $names), $accepted);
        foreach (['name', 'department', 'joined_on', 'gross'] as $key) {
            if ($columns[$key] === null) {
                throw new ValidationError('The column "' . self::COLUMNS[$key][0] . '" is missing. '
                    . 'Please use the sample file.');
            }
        }
        $cells = static fn (array $row): array => array_map(
            static fn (?int $column): mixed => $column === null ? null : ($row[$column] ?? null), $columns);
        return $db->transaction(static function () use ($db, $actor, $sheet, $cells): string {
            $added = $skipped = 0;
            $errors = [];
            foreach ($sheet->rows as $number => $row) {
                $cell = $cells($row);
                $text = array_map(static fn (mixed $value): string => Validation::squash(Validation::string($value)), $cell);
                if ($text['name'] === '') {
                    continue;
                }
                if ($text['code'] !== '' && $db->row('SELECT 1 FROM employees WHERE code = ?', [$text['code']])) {
                    $skipped++;
                    continue;
                }
                try {
                    [$values, $gross, $basic, $leave] = self::readRow($db, $cell, $text);
                    $id = self::create($db, $actor, $values, $gross, $basic);
                    if ($leave !== null) {
                        MonthNumbers::set($db, $actor, $id, Month::current(), ['leave_balance' => $leave]);
                    }
                    $added++;
                } catch (AppError $error) {
                    $errors[] = "Row $number ({$text['name']}): " . implode(' ', $error->errors);
                }
            }
            if ($errors) {
                $more = count($errors) - 15;
                throw new ValidationError([...array_slice($errors, 0, 15),
                    ...($more > 0 ? ["$more more rows have mistakes."] : []), 'Nothing was imported.']);
            }
            return "$added employee(s) added." . ($skipped ? " $skipped with a known employee ID were skipped." : '');
        });
    }

    /** @return array{array, int, int|null, int|null} values, gross and basic salary, and the leave balance */
    private static function readRow(Db $db, array $cell, array $text): array
    {
        $errors = [];
        $read = static function (string $key, callable $parser) use ($cell, $text, &$errors): mixed {
            if ($text[$key] === '') {
                return null;
            }
            try {
                return $parser($cell[$key]);
            } catch (BadValue $error) {
                $message = $error->getMessage();
                $errors[] = (preg_match('/^(is|must|can) /', $message) ? self::COLUMNS[$key][0] . " $message" : $message) . '.';
                return null;
            }
        };
        $list = static fn (array $options): callable => static function (mixed $value) use ($options): int {
            $found = array_search(Sheet::simplify(Validation::string($value)),
                array_map(Sheet::simplify(...), $options), true);
            return $found === false ? throw new BadValue('is not known: ' . Validation::string($value)) : $found;
        };
        $yesNo = static fn (string $key): int => in_array(Sheet::simplify($text[$key]), ['no', 'n', '0', 'false'], true) ? 0 : 1;
        $leave = $read('leave_balance', Leaves::parseDays(...));
        $values = [
            'code' => $text['code'] !== '' ? $text['code'] : self::nextCode($db),
            'device_code' => $text['device_code'], 'name' => $text['name'],
            'branch' => $text['branch'] === '' ? '' : (string) $read('branch',
                static fn (mixed $value): string => Columns::branch(Validation::string($value))),
            'department_id' => $read('department', $list(Shifts::departments($db))) ?? 0,
            'designation' => $text['designation'],
            'week_off' => $read('week_off', $list([7 => 'Any'] + self::WEEK_OFF)) ?? Settings::all($db)['week_off'],
            'joined_on' => $read('joined_on', Validation::date(...)) ?? '',
            'phone' => $read('phone', Validation::phone(...)) ?? '',
            'has_pf' => $yesNo('has_pf'), 'has_esi' => $yesNo('has_esi'), 'uan' => $text['uan'], 'esi_no' => $text['esi_no'],
            'bank_account' => $text['bank_account'], 'bank_ifsc' => strtoupper($text['bank_ifsc']),
        ];
        $gross = $read('gross', Validation::money(...));
        $basic = $read('basic', Validation::money(...));
        if (!$errors && ($values['joined_on'] === '' || $gross === null)) {
            $errors[] = 'Joining date and monthly gross are required.';
        }
        if ($errors) {
            throw new ValidationError($errors);
        }
        return [$values, $gross, $basic, $leave];
    }
}
