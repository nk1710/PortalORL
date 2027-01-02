<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Personal;
use Attendance\Services\Accounts;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Leaves;
use Attendance\Services\MasterData;
use Attendance\Services\MonthNumbers;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Services\Teams;
use Attendance\Web;
use MedCare\AppError;
use Attendance\Branches;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Validation;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Pages of an admin for employees, their salaries and their logins. */
final class EmployeePages
{
    public static function index(Db $db): Response
    {
        $branch = Request::query('branch');
        $status = Request::query('status', 'active');
        $status = in_array($status, ['active', 'left', 'all'], true) ? $status : 'active';
        $department = (int) Request::query('department');
        $text = Shared::searchText();
        return Web::page('admin/employees', 'Employees', ['text' => $text, 'branch' => $branch, 'department' => $department,
            'status' => $status, 'departments' => Shifts::departments($db),
            'page' => Page::ofQuery($db, Employees::search($text, Branches::exists($branch) ? $branch : '', $department, $status)),
            'withoutLogin' => count(self::withoutLogin($db))]);
    }

    private static function withoutLogin(Db $db): array
    {
        return array_filter($db->all(...Employees::search('', '', 0, 'active')),
            static fn (array $employee): bool => $employee['password_hash'] === null);
    }

    /** Choice of the department list that adds the department in the field next to it */
    private const NEW_DEPARTMENT = 'new';

    private static function read(FormReader $form): array
    {
        $isNewDepartment = Request::form('department_id') === self::NEW_DEPARTMENT;
        $shift = $form->int('shift_id', 'Usual shift');
        $employment = $form->choice('employment', 'Full time or part time', array_keys(Employees::EMPLOYMENT));
        $texts = [];
        foreach (MasterData::LENGTHS as $key => $length) {
            $texts[$key] = $form->text($key, MasterData::COLUMNS[$key]['label'], false, $length);
        }
        return $texts + [
            'code' => $form->text('code', 'Employee ID', true, 20),
            'device_code' => $form->text('device_code', 'Biometric ID', false, 30),
            'name' => $form->text('name', 'Name', true, 100),
            'branch' => $form->choice('branch', 'Branch', ['', ...array_keys(Branches::ALL)]),
            'department_id' => $isNewDepartment ? 0 : $form->int('department_id', 'Department') ?? 0,
            'new_department' => $isNewDepartment
                ? $form->text('new_department', 'Name of the new department', true, Shifts::DEPARTMENT_LENGTH) : '',
            'employment' => $employment,
            'daily_minutes' => $employment === 'PART'
                ? $form->parsed('daily_hours', 'Agreed hours per day', Employees::parseHours(...)) : null,
            'shift_id' => $shift ?: null,
            'week_off' => $form->parsed('week_off', 'Weekly day off', Validation::int(...), true, 0, 7) ?? 7,
            'monthly_offs' => $form->parsed('monthly_offs', 'Monthly off', Validation::int(...), false, 0, 31),
            'joined_on' => $form->parsed('joined_on', 'Joining date', Validation::date(...)) ?? '',
            'left_on' => $form->parsed('left_on', 'Last working day', Validation::date(...), false),
            'phone' => $form->parsed('phone', 'Mobile', Validation::phone(...), false) ?? '',
            'gender' => $form->choice('gender', 'Gender', array_keys(Employees::GENDERS)),
            'born_on' => $form->parsed('born_on', 'Date of birth', Personal::birthday(...), false),
            'email' => $form->parsed('email', 'E-mail', Personal::email(...), false) ?? '',
            'permanent_pin' => $form->parsed('permanent_pin', 'PIN of the permanent address', Personal::pin(...), false) ?? '',
            'current_pin' => $form->parsed('current_pin', 'PIN of the current address', Personal::pin(...), false) ?? '',
            'pan' => $form->parsed('pan', 'PAN', Personal::pan(...), false) ?? '',
            'aadhaar' => $form->parsed('aadhaar', 'Aadhaar number', Personal::aadhaar(...), false) ?? '',
            'has_pf' => (int) Request::has('has_pf'),
            'has_esi' => (int) Request::has('has_esi'),
            'uan' => $form->text('uan', 'UAN', false, 20),
            'esi_no' => $form->text('esi_no', 'ESIC number', false, 20),
            'bank_account' => $form->text('bank_account', 'Bank account', false, 30),
            'bank_ifsc' => strtoupper($form->text('bank_ifsc', 'IFSC', false, 11)),
        ];
    }

    /** The values of the form, with the department that is added now. */
    private static function withDepartment(Db $db, array $values): array
    {
        return $values['new_department'] === '' ? $values
            : ['department_id' => Shifts::departmentId($db, Web::actor(), $values['new_department'])] + $values;
    }

    public static function create(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = self::read($form);
                $gross = $form->money('gross', 'Monthly gross');
                $basic = $form->money('basic', 'Basic', false);
                $leave = $form->parsed('leave_balance', 'Leave balance', Leaves::parseBalance(...), false);
                $supervisor = $form->int('supervisor_id', 'Supervisor', false) ?: null;
                $form->check();
                $id = $db->transaction(static function () use ($db, $values, $gross, $basic, $leave, $supervisor): int {
                    $id = Employees::create($db, Web::actor(), self::withDepartment($db, $values), $gross, $basic);
                    Teams::save($db, Web::actor(), [$id => $supervisor]);
                    if ($leave !== null) {
                        MonthNumbers::set($db, Web::actor(), $id, Month::current(), ['leave_balance' => $leave]);
                    }
                    return $id;
                });
                Shared::flash("{$values['name']} was added. Create the login below.");
                return Web::redirect("/admin/employees/$id");
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return self::form($db, ['code' => Employees::nextCode($db), 'week_off' => Settings::all($db)['week_off'],
            'supervisor_id' => null] + Employees::BLANK, null);
    }

    /** Shows the form with the saved values, or with the entered ones after a mistake. */
    private static function form(Db $db, array $employee, ?int $id): Response
    {
        if (Request::method() === 'POST') {
            foreach ($employee as $key => $value) {
                $employee[$key] = str_starts_with($key, 'has_') ? (int) Request::has($key)
                    : (Request::has($key) ? Request::form($key) : $value);
            }
        }
        return Web::page('admin/employee', $id === null ? 'New employee' : $employee['name'], [
            'employee' => $employee, 'id' => $id, 'departments' => Shifts::departments($db), 'shifts' => Shifts::all($db),
            'supervisors' => array_filter(TeamPages::choices($db), static fn (array $row): bool => $row['id'] !== $id),
            'settings' => Settings::all($db), 'salaries' => $id === null ? [] : Employees::salaries($db, $id),
            'balance' => $id === null ? 0 : Leaves::balance($db, Employees::get($db, $id)),
            'usual' => $id === null ? [0, 0] : Days::usualMinutes($db, $id)]);
    }

    /** Says when the punches do not fit a part-time job, because the payslip has to show how somebody really works. */
    private static function checkHours(Db $db, int $id, array $values): void
    {
        [$days, $minutes] = $values['employment'] === 'PART' ? Days::usualMinutes($db, $id) : [0, 0];
        if ($days >= 5 && $minutes > $values['daily_minutes'] + 60) {
            Shared::flash("{$values['name']} is entered as " . lcfirst(Employees::employmentLabel($values)) . ', but the punches of the last '
                . "$days days show " . hours($minutes) . ' hours a day. Please check which one is right: it is printed on the payslip.', 'warning');
        }
    }

    public static function edit(Db $db, int $id): Response
    {
        $employee = Employees::get($db, $id);
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = self::read($form) + ['login_active' => (int) Request::has('login_active')];
                $supervisor = $form->int('supervisor_id', 'Supervisor', false) ?: null;
                $form->check();
                $db->transaction(static function () use ($db, $id, $values, $supervisor): void {
                    Employees::update($db, Web::actor(), $id, self::withDepartment($db, $values));
                    Teams::save($db, Web::actor(), [$id => $supervisor]);
                });
                Shared::flash('The changes were saved.');
                self::checkHours($db, $id, $values);
                return Web::redirect("/admin/employees/$id");
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return self::form($db, $employee, $id);
    }

    public static function salary(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): void {
            $form = new FormReader();
            $month = $form->parsed('from_month', 'Valid from', Month::parse(...));
            $gross = $form->money('gross', 'Monthly gross');
            $basic = $form->money('basic', 'Basic', false);
            $form->check();
            Employees::setSalary($db, Web::actor(), $id, $month, $gross, $basic);
        }, 'The salary was saved. It stays the same every month until you change it again.', "/admin/employees/$id");
    }

    public static function resetLogin(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): string {
            $employee = Employees::get($db, $id);
            $password = Accounts::resetEmployee($db, Web::actor(), $employee);
            return "Login of {$employee['name']}: name, mobile number or employee ID {$employee['code']}, first password $password. "
                . 'The portal offers to change it at every login.';
        }, '', "/admin/employees/$id");
    }

    /** Makes a login for everybody who has none, and downloads the first passwords as an Excel file. */
    public static function createLogins(Db $db): Response
    {
        $logins = [];
        foreach (self::withoutLogin($db) as $employee) {
            $logins[] = [$employee['code'], $employee['name'], $employee['phone'], Accounts::resetEmployee($db, Web::actor(), $employee)];
        }
        if (!$logins) {
            Shared::flash('Everybody has a login already.', 'info');
            return Web::redirect('/admin/employees');
        }
        return AttendancePages::excel(Files::logins($logins), 'employee-logins');
    }

    public static function import(Db $db): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static fn (): string => AttendancePages::withUpload(
                static fn (string $file): string => Employees::import($db, Web::actor(), $file)), '', '/admin/employees/import');
        }
        return Web::page('admin/employee_import', 'Import staff list');
    }

    public static function sample(Db $db): Response
    {
        return AttendancePages::excel(Files::staffSample(), 'staff-list-sample');
    }
}
