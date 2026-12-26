<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Services\Accounts;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Leaves;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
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

    private static function read(FormReader $form): array
    {
        $opening = $form->parsed('leave_opening', 'Leave balance', Leaves::parseDays(...), false);
        $openingMonth = $form->parsed('leave_opening_month', 'Month of the leave balance', Month::parse(...), $opening !== null);
        $shift = $form->int('shift_id', 'Usual shift');
        return [
            'code' => $form->text('code', 'Employee ID', true, 20),
            'device_code' => $form->text('device_code', 'Biometric ID', false, 30),
            'name' => $form->text('name', 'Name', true, 100),
            'branch' => $form->choice('branch', 'Branch', ['', ...array_keys(Branches::ALL)]),
            'department_id' => $form->int('department_id', 'Department') ?? 0,
            'designation' => $form->text('designation', 'Designation', false, 100),
            'shift_id' => $shift ?: null,
            'week_off' => $form->parsed('week_off', 'Weekly day off', Validation::int(...), true, 0, 7) ?? 7,
            'joined_on' => $form->parsed('joined_on', 'Joining date', Validation::date(...)) ?? '',
            'left_on' => $form->parsed('left_on', 'Last working day', Validation::date(...), false),
            'phone' => $form->parsed('phone', 'Mobile', Validation::phone(...), false) ?? '',
            'has_pf' => (int) Request::has('has_pf'),
            'has_esi' => (int) Request::has('has_esi'),
            'uan' => $form->text('uan', 'UAN', false, 20),
            'esi_no' => $form->text('esi_no', 'ESIC number', false, 20),
            'bank_account' => $form->text('bank_account', 'Bank account', false, 30),
            'bank_ifsc' => strtoupper($form->text('bank_ifsc', 'IFSC', false, 11)),
            'leave_opening' => $opening,
            'leave_opening_month' => $opening === null ? null : $openingMonth,
        ];
    }

    public static function create(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = self::read($form);
                $gross = $form->money('gross', 'Monthly gross');
                $basic = $form->money('basic', 'Basic', false);
                $form->check();
                $id = Employees::create($db, Web::actor(), $values, $gross, $basic);
                Shared::flash("{$values['name']} was added. Create the login below.");
                return Web::redirect("/admin/employees/$id");
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return self::form($db, ['code' => Employees::nextCode($db), 'week_off' => Settings::all($db)['week_off']] + Employees::BLANK, null);
    }

    /** Shows the form with the saved values, or with the entered ones after a mistake. */
    private static function form(Db $db, array $employee, ?int $id): Response
    {
        if (Request::method() === 'POST') {
            foreach ($employee as $key => $value) {
                $employee[$key] = str_starts_with($key, 'has_') ? (int) Request::has($key)
                    : ($key === 'leave_opening' ? $value : (Request::has($key) ? Request::form($key) : $value));
            }
        }
        return Web::page('admin/employee', $id === null ? 'New employee' : $employee['name'], [
            'employee' => $employee, 'id' => $id, 'departments' => Shifts::departments($db), 'shifts' => Shifts::all($db),
            'settings' => Settings::all($db), 'salaries' => $id === null ? [] : Employees::salaries($db, $id),
            'balance' => $id === null ? 0 : Leaves::balance($db, Employees::get($db, $id))]);
    }

    public static function edit(Db $db, int $id): Response
    {
        $employee = Employees::get($db, $id);
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = self::read($form) + ['login_active' => (int) Request::has('login_active')];
                $form->check();
                Employees::update($db, Web::actor(), $id, $values);
                Shared::flash('The changes were saved.');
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
        }, 'The salary was saved.', "/admin/employees/$id");
    }

    public static function resetLogin(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): string {
            $employee = Employees::get($db, $id);
            $password = Accounts::resetEmployee($db, Web::actor(), $employee);
            return "Login of {$employee['name']}: employee ID {$employee['code']}, first password $password. "
                . 'Please write it down now, it is shown only once. It has to be changed at the first login.';
        }, '', "/admin/employees/$id");
    }

    /** Makes a login for everybody who has none, and downloads the first passwords as an Excel file. */
    public static function createLogins(Db $db): Response
    {
        $logins = [];
        foreach (self::withoutLogin($db) as $employee) {
            $logins[] = [$employee['code'], $employee['name'], Accounts::resetEmployee($db, Web::actor(), $employee)];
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

    /** Leave balances of employees who are already in the list. */
    public static function importLeave(Db $db): Response
    {
        return Web::run(static function () use ($db): string {
            $form = new FormReader();
            $month = $form->parsed('month', 'Balance of the month', Month::parse(...));
            $form->check();
            $count = AttendancePages::withUpload(
                static fn (string $file): int => Leaves::importBalances($db, Web::actor(), $file, $month));
            return "The leave balance of $count employee(s) was set for " . Month::name($month) . '.';
        }, '', '/admin/employees/import');
    }

    public static function sample(Db $db): Response
    {
        return AttendancePages::excel(Files::staffSample(), 'staff-list-sample');
    }
}
