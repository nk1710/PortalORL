<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Branches;
use Attendance\Month;
use Attendance\Personal;
use MedCare\Actor;
use MedCare\AppError;
use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Services\Audit;
use MedCare\Spreadsheet\Sheet;
use MedCare\Units;
use MedCare\Validation;
use MedCare\ValidationError;

/** The master data sheet of the hospital: all data of every employee, with import from Excel. */
final class MasterData
{
    /** Columns in the order of the sheet: heading, kind of value, and other accepted headings (simplified). */
    public const COLUMNS = [
        'number' => ['label' => 'SR. NO.', 'kind' => 'number', 'names' => []],
        'code' => ['label' => 'EMP ID', 'kind' => 'code', 'names' => ['employeeid', 'empcode', 'employeecode']],
        'name' => ['label' => 'EMPLOYEE NAME', 'kind' => 'text', 'names' => ['name', 'fullname']],
        'gender' => ['label' => 'GENDER', 'kind' => 'text', 'names' => ['sex']],
        'joined_on' => ['label' => 'DOJ', 'kind' => 'date', 'names' => ['dateofjoining', 'joiningdate', 'joinedon']],
        'department' => ['label' => 'DEPARTMENT', 'kind' => 'text', 'names' => ['dept']],
        'designation' => ['label' => 'DESIGNATION', 'kind' => 'text', 'names' => ['post']],
        'payroll_status' => ['label' => 'PAYROLL STATUS', 'kind' => 'text', 'names' => []],
        'branch' => ['label' => 'UNIT', 'kind' => 'text', 'names' => ['branch', 'location']],
        'pan' => ['label' => 'PAN CARD', 'kind' => 'code', 'names' => ['pan', 'panno', 'pannumber', 'pancardno', 'pancardnumber']],
        'aadhaar' => ['label' => 'AADHAAR CARD', 'kind' => 'code', 'names' => ['adharcard', 'aadharcard', 'adhaarcard', 'adhar',
            'aadhar', 'adhaar', 'aadhaar', 'adharno', 'aadharno', 'aadhaarno', 'adharcardno', 'aadharcardno', 'aadhaarcardno',
            'adharnumber', 'aadharnumber', 'aadhaarnumber']],
        'phone' => ['label' => 'PHONE NO', 'kind' => 'code', 'names' => ['phone', 'phonenumber', 'mobile', 'mobileno',
            'mobilenumber', 'contactno', 'contactnumber']],
        'born_on' => ['label' => 'DOB', 'kind' => 'date', 'names' => ['dateofbirth', 'birthdate']],
        'email' => ['label' => 'E-MAIL ID', 'kind' => 'text', 'names' => ['email', 'mailid']],
        'permanent_address' => ['label' => 'PERMANENT ADDRESS', 'kind' => 'text', 'names' => ['permanentadress', 'permanentaddres']],
        'permanent_pin' => ['label' => 'PIN', 'kind' => 'code', 'names' => ['permanentpin']],
        'current_address' => ['label' => 'CURRENT ADDRESS', 'kind' => 'text', 'names' => ['curentaddres', 'curentaddress',
            'currentaddres', 'currentadress', 'curentadress', 'presentaddress']],
        'current_pin' => ['label' => 'PIN', 'kind' => 'code', 'names' => ['currentpin']],
        'father_name' => ['label' => "FATHER'S NAME", 'kind' => 'text', 'names' => ['fathername']],
        'spouse_name' => ['label' => 'SPOUSE NAME', 'kind' => 'text', 'names' => ['spousesname', 'husbandname', 'wifename']],
        'bank_name' => ['label' => 'BANK NAME', 'kind' => 'text', 'names' => ['bank']],
        'bank_account' => ['label' => 'ACCOUNT NUMBER', 'kind' => 'code', 'names' => ['accountno', 'bankaccount',
            'bankaccountno', 'bankaccountnumber']],
        'bank_ifsc' => ['label' => 'IFSC CODE', 'kind' => 'code', 'names' => ['ifsc', 'ifscno']],
        'gross' => ['label' => 'SALARY/MONTH', 'kind' => 'money', 'names' => ['monthlysalary', 'monthlygross', 'grosssalary',
            'gross', 'salary']],
        'left_on' => ['label' => 'DOL', 'kind' => 'date', 'names' => ['dateofleaving', 'leavingdate', 'lastworkingday']],
        'status' => ['label' => 'STATUS', 'kind' => 'text', 'names' => []],
        'assets' => ['label' => 'ASSETS', 'kind' => 'text', 'names' => []],
        'remarks' => ['label' => 'REMARKS', 'kind' => 'text', 'names' => ['remark']],
    ];
    /** Longest text of the columns without a parser */
    public const LENGTHS = ['designation' => 100, 'payroll_status' => 50, 'permanent_address' => 300, 'current_address' => 300,
        'father_name' => 100, 'spouse_name' => 100, 'bank_name' => 100, 'assets' => 300, 'remarks' => 500];
    private const SIMILAR_PERCENT = 70;
    private const ALMOST_SAME_PERCENT = 88;

    /** Values of one employee of Employees::search() by column: days, money in paise and texts. */
    public static function row(array $employee, int $number): array
    {
        $values = ['number' => $number, 'branch' => Branches::label($employee['branch']),
            'status' => self::hasLeft($employee) ? 'Left' : 'Working'] + $employee;
        return array_replace(self::COLUMNS, array_intersect_key($values, self::COLUMNS));
    }

    public static function hasLeft(array $employee): bool
    {
        return $employee['left_on'] !== null && $employee['left_on'] < Clock::today();
    }

    // --- Import ---------------------------------------------------------------------------

    /**
     * Adds and changes employees from the sheet. Empty cells change nothing.
     *
     * A wrong value, such as an Aadhaar number with 11 digits, is left out and reported. When it is not clear whom a
     * row belongs to, nothing is imported at all.
     *
     * @param string $month a different salary counts from this month on
     * @param bool $takesCodes employees are found by their name, and get the employee ID of the sheet
     * @return array{added: list<string>, changed: list<string>, same: int, problems: list<array>}
     */
    public static function import(Db $db, Actor $actor, string $file, string $month, bool $addsDepartments, bool $takesCodes): array
    {
        $sheet = Sheet::read($file, array_merge(...array_values(array_map(self::names(...), array_keys(self::COLUMNS)))));
        $columns = self::columns($sheet);
        if ($columns['name'] === null) {
            throw new ValidationError('The column "EMPLOYEE NAME" is missing. Please use the format of this page.');
        }
        return $db->transaction(static function () use ($db, $actor, $sheet, $columns, $month, $addsDepartments, $takesCodes): array {
            $rows = self::rows($db, $sheet, $columns, $takesCodes);
            if ($takesCodes) {
                self::moveCodes($db, $actor, $rows);
            }
            $result = ['added' => [], 'changed' => [], 'same' => 0, 'problems' => []];
            $errors = [];
            foreach ($rows as $line => $row) {
                $problems = [];
                try {
                    $kind = self::save($db, $actor, $row, $month, $addsDepartments, $problems);
                    if ($kind === 'same') {
                        $result['same']++;
                    } else {
                        $result[$kind][] = $row['label'];
                    }
                } catch (AppError $error) {
                    $errors[] = "Row $line ({$row['label']}): " . implode(' ', $error->errors);
                }
                foreach ($problems as [$key, $message]) {
                    $result['problems'][] = ['line' => $line, 'name' => $row['label'],
                        'column' => self::COLUMNS[$key]['label'], 'message' => $message];
                }
            }
            self::refuse($errors);
            return $result;
        });
    }

    private static function refuse(array $errors): void
    {
        if ($errors) {
            $more = count($errors) - 20;
            throw new ValidationError([...array_slice($errors, 0, 20), ...($more > 0 ? ["$more more rows have mistakes."] : []),
                'Nothing was imported.']);
        }
    }

    /** @return list<string> simplified headings of a column */
    private static function names(string $key): array
    {
        return [Sheet::simplify(self::COLUMNS[$key]['label']), ...self::COLUMNS[$key]['names']];
    }

    /** @return array<string, int|null> key => column. A "PIN" belongs to the address on its left. */
    private static function columns(Sheet $sheet): array
    {
        $columns = array_map(static fn (string $key): ?int => Columns::find($sheet, self::names($key)),
            array_combine(array_keys(self::COLUMNS), array_keys(self::COLUMNS)));
        foreach (['permanent', 'current'] as $place) {
            $index = $columns["{$place}_address"];
            $columns["{$place}_pin"] = $index !== null
                && in_array(Sheet::simplify($sheet->headers[$index + 1] ?? ''), ['pin', 'pincode', "{$place}pin"], true) ? $index + 1 : null;
        }
        return $columns;
    }

    /**
     * Finds out whom each row belongs to.
     *
     * @return array<int, array{label: string, employee: array|null, cell: array, text: array}> by row number
     */
    private static function rows(Db $db, Sheet $sheet, array $columns, bool $takesCodes): array
    {
        $byCode = $byName = $rows = $seen = $errors = [];
        foreach ($db->all('SELECT * FROM employees ORDER BY left_on IS NOT NULL, id') as $employee) {
            $byCode[mb_strtolower($employee['code'])] = $employee;
            $byName[Employees::nameKey($employee['name'])][] = $employee;
        }
        foreach ($sheet->rows as $line => $row) {
            $cell = array_map(static fn (?int $column): mixed => $column === null ? null : ($row[$column] ?? null), $columns);
            $text = array_map(static fn (mixed $value): string => Validation::squash(Validation::string($value)), $cell);
            if ($text['name'] === '' && $text['code'] === '') {
                continue;
            }
            $label = $text['name'] !== '' ? $text['name'] : $text['code'];
            try {
                $employee = self::find($text, $byCode, $byName, $takesCodes);
                $key = $employee['id'] ?? Employees::nameKey($text['name']) . ' ' . mb_strtolower($text['code']);
                if (isset($seen[$key])) {
                    throw new BadValue("is the same person as row $seen[$key]");
                }
                $seen[$key] = $line;
                $rows[$line] = ['label' => $label, 'employee' => $employee, 'cell' => $cell, 'text' => $text];
            } catch (BadValue $error) {
                $errors[] = "Row $line ($label) {$error->getMessage()}.";
            }
        }
        self::refuse($errors);
        return $rows ?: throw new ValidationError('There are no employees in the file. Nothing was imported.');
    }

    /** The employee of a row, or null for a new one. */
    private static function find(array $text, array $byCode, array $byName, bool $takesCodes): ?array
    {
        $known = $text['code'] === '' ? null : ($byCode[mb_strtolower($text['code'])] ?? null);
        $named = $text['name'] === '' ? [] : ($byName[Employees::nameKey($text['name'])] ?? []);
        if (count($named) > 1 && !in_array($known, $named, true)) {
            throw new BadValue('fits more than one employee: ' . implode(', ', array_column($named, 'code'))
                . '. Please write the right employee ID');
        }
        if ($takesCodes && $named) {
            return in_array($known, $named, true) ? $known : $named[0];
        }
        if ($known) {
            if ($text['name'] === '' || self::likeness($known['name'], $text['name']) >= self::SIMILAR_PERCENT) {
                return $known;
            }
            if (!$takesCodes) {
                throw new BadValue("has the employee ID {$known['code']}, but this ID belongs to {$known['name']}. "
                    . 'Please correct the ID, or tick "Take the employee IDs from the file"');
            }
            // Otherwise this is a new employee, and the ID may be free when its owner has got another one.
        }
        if ($text['code'] !== '' && $named) {
            throw new BadValue("has the ID {$text['code']} in the file, but {$named[0]['code']} here. "
                . 'Please correct the ID, or tick "Take the employee IDs from the file"');
        }
        if ($named) {
            return $named[0];
        }
        if ($text['name'] === '') {
            throw new BadValue('is an unknown employee ID without a name');
        }
        foreach ($text['code'] === '' ? $byName : [] as $employees) {
            if (self::likeness($employees[0]['name'], $text['name']) >= self::ALMOST_SAME_PERCENT) {
                throw new BadValue("looks like {$employees[0]['name']} ({$employees[0]['code']}). "
                    . 'Please write this employee ID, or a new one if it is somebody else');
            }
        }
        return null;
    }

    /** How much two names have in common, in percent. */
    private static function likeness(string $first, string $second): float
    {
        [$first, $second] = [Employees::nameKey($first), Employees::nameKey($second)];
        if ($first !== '' && $second !== '' && (str_contains($first, $second) || str_contains($second, $first))) {
            return 100;
        }
        similar_text($first, $second, $percent);
        return $percent;
    }

    /** Gives known employees the IDs of the sheet. Two of them can also swap their IDs. */
    private static function moveCodes(Db $db, Actor $actor, array &$rows): void
    {
        $moved = array_filter($rows, static fn (array $row): bool => $row['employee'] !== null && $row['text']['code'] !== ''
            && $row['text']['code'] !== $row['employee']['code']);
        foreach ($moved as $row) {
            $db->update('employees', $row['employee']['id'], ['code' => "~{$row['employee']['id']}"]);
        }
        $errors = [];
        foreach ($moved as $line => $row) {
            ['employee' => $employee, 'text' => ['code' => $code]] = $row;
            $other = $db->value('SELECT name FROM employees WHERE code = ?', [$code]);
            if ($other !== null || !preg_match(Employees::CODE_PATTERN, $code)) {
                $errors[] = "Row $line ({$row['label']}): the employee ID '$code' "
                    . ($other !== null ? "belongs to $other." : 'can only have letters, digits, "-", "_" and "/", and 20 characters.');
                continue;
            }
            $db->update('employees', $employee['id'], ['code' => $code]);
            Audit::record($db, $actor, 'UPDATE', 'employee', $employee['code'], ['code' => $employee['code']], ['code' => $code]);
            $rows[$line]['employee'] = ['code' => $code, 'is_moved' => true] + $employee;
        }
        self::refuse($errors);
    }

    /** Parsers of the columns that are not simple texts */
    private static function parsers(): array
    {
        return ['gender' => Personal::gender(...), 'joined_on' => Validation::date(...), 'pan' => Personal::pan(...),
            'aadhaar' => Personal::aadhaar(...), 'phone' => Validation::phone(...), 'born_on' => Personal::birthday(...),
            'email' => Personal::email(...), 'permanent_pin' => Personal::pin(...), 'current_pin' => Personal::pin(...),
            'bank_account' => Personal::bankAccount(...), 'bank_ifsc' => Personal::ifsc(...), 'left_on' => Validation::date(...),
            'gross' => static fn (mixed $value): int => Validation::money($value),
            'branch' => static function (mixed $value): string {
                $unit = Sheet::simplify(Validation::string($value));
                foreach (Branches::ALL as $slug => $label) {
                    if (str_contains($unit, Sheet::simplify($label))) {
                        return $slug;
                    }
                }
                throw new BadValue('is not one of ' . implode(', ', Branches::ALL));
            }];
    }

    /**
     * Saves one row.
     *
     * @param list<array{string, string}> $problems gets the column and the reason of every value that is left out
     * @return string "added", "changed" or "same"
     */
    private static function save(Db $db, Actor $actor, array $row, string $month, bool $addsDepartments, array &$problems): string
    {
        ['employee' => $employee, 'cell' => $cell, 'text' => $text] = $row;
        $id = $employee['id'] ?? null;
        $values = [];
        foreach (self::parsers() as $key => $parser) {
            if ($text[$key] === '') {
                continue;
            }
            try {
                $values[$key] = $parser($cell[$key]);
            } catch (BadValue $error) {
                $problems[] = [$key, self::shown($key, $text[$key]) . ' ' . $error->getMessage()];
            }
        }
        foreach (self::LENGTHS as $key => $length) {
            if (mb_strlen($text[$key]) > $length) {
                $problems[] = [$key, "is longer than $length characters"];
            } elseif ($text[$key] !== '') {
                $values[$key] = $text[$key];
            }
        }
        if ($text['name'] !== '') {
            $values['name'] = mb_substr($text['name'], 0, 100);
        }
        foreach (['pan', 'aadhaar'] as $key) {
            $owner = isset($values[$key]) ? Employees::ownerOf($db, $key, $values[$key], $id) : null;
            if ($owner !== null) {
                $problems[] = [$key, self::shown($key, $text[$key]) . " belongs to $owner already"];
                unset($values[$key]);
            }
        }
        $joined = $values['joined_on'] ?? $employee['joined_on'] ?? null;
        if (isset($values['left_on']) && $joined !== null && $values['left_on'] < $joined) {
            $problems[] = ['left_on', "{$text['left_on']} is before the joining date"];
            unset($values['left_on']);
        }
        $hasLeft = preg_match('/left|inactive|resign|terminat|relie?v|exit|not working/i', $text['status']) === 1;
        if ($hasLeft && ($values['left_on'] ?? $employee['left_on'] ?? null) === null) {
            $problems[] = ['status', "is \"{$text['status']}\", but there is no last working day (DOL). Until it is entered, this person counts as working"];
        }
        if ($text['department'] !== '') {
            $department = self::department($db, $actor, $text['department'], $addsDepartments);
            if ($department !== null) {
                $values['department_id'] = $department;
            } elseif ($id !== null) {
                $problems[] = ['department', "\"{$text['department']}\" does not exist. The department stays as it was"];
            }
        }
        $gross = $values['gross'] ?? null;
        unset($values['gross']);
        return $id === null ? self::add($db, $actor, $values, $text, $gross, $problems)
            : self::change($db, $actor, $employee, $values, $gross, $month, $problems);
    }

    /** A value for the list of problems. Only the end of a secret number is shown. */
    private static function shown(string $key, string $text): string
    {
        return in_array($key, ['pan', 'aadhaar', 'bank_account'], true) && mb_strlen($text) > 6 ? '…' . mb_substr($text, -4) : "\"$text\"";
    }

    private static function department(Db $db, Actor $actor, string $name, bool $isAdded): ?int
    {
        foreach (Shifts::departments($db) as $id => $known) {
            if (Sheet::simplify($known) === Sheet::simplify($name)) {
                return $id;
            }
        }
        return $isAdded ? Shifts::addDepartment($db, $actor, mb_substr($name, 0, Shifts::DEPARTMENT_LENGTH)) : null;
    }

    private static function add(Db $db, Actor $actor, array $values, array $text, ?int $gross, array &$problems): string
    {
        $missing = array_filter(['DOJ' => !isset($values['joined_on']), 'DEPARTMENT' => !isset($values['department_id'])]);
        if ($missing) {
            throw new ValidationError('This is a new employee, so ' . implode(' and ', array_keys($missing)) . ' must be there'
                . (isset($missing['DEPARTMENT']) && $text['department'] !== ''
                    ? ", and the department \"{$text['department']}\" does not exist. Tick \"Add new departments\", or add it first" : '') . '.');
        }
        if ($gross === null) {
            $problems[] = ['gross', 'is missing. There is no payslip until the salary is entered'];
        }
        Employees::create($db, $actor, $values + ['code' => $text['code'] !== '' ? $text['code'] : Employees::nextCode($db),
            'week_off' => Settings::all($db)['week_off']], $gross, null);
        return 'added';
    }

    private static function change(Db $db, Actor $actor, array $employee, array $values, ?int $gross, string $month,
                                   array &$problems): string
    {
        $id = $employee['id'];
        if (isset($values['department_id']) && $values['department_id'] !== $employee['department_id']) {
            $values['shift_id'] = null; // the usual shift belongs to the old department
        }
        $changed = array_filter($values, static fn (mixed $value, string $key): bool => $employee[$key] !== $value, ARRAY_FILTER_USE_BOTH);
        Employees::update($db, $actor, $id, $changed);
        if ($gross !== null) {
            $month = max($month, substr($values['joined_on'] ?? $employee['joined_on'], 0, 7));
            $old = Employees::salary($db, $id, $month);
            if ($old === null || $old['gross'] !== $gross) {
                try {
                    // The basic salary keeps its share of the gross.
                    Employees::setSalary($db, $actor, $id, $month, $gross, $old === null ? null
                        : Units::roundToRupee(Units::divideHalfUp($old['basic'] * $gross, $old['gross'])));
                    $changed['gross'] = $gross;
                } catch (ValidationError $error) {
                    $problems[] = ['gross', implode(' ', $error->errors)];
                }
            }
        }
        return $changed || isset($employee['is_moved']) ? 'changed' : 'same';
    }
}
