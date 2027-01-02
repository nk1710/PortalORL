<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Services\Accounts;
use Attendance\Services\Days;
use Attendance\Services\Leaves;
use Attendance\Services\Offices;
use Attendance\Services\Payroll;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Store;
use Attendance\Web;
use MedCare\AppError;
use MedCare\BadValue;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\Audit;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Rules, shifts, admins, audit log and backup. */
final class SettingsPages
{
    /** Whole numbers: key => [label, smallest, largest] */
    private const NUMBERS = [
        'week_off' => ['Weekly day off', 0, 7],
        'grace_minutes' => ['Minutes allowed to be late', 0, 240],
        'full_day_percent' => ['Share of the shift for a full day', 1, 100],
        'half_day_percent' => ['Share of the shift for a half day', 1, 100],
        'lates_per_half_day' => ['Late days that cost half a day', 0, 31],
        'leave_wait_months' => ['Months without leave', 0, 24],
        'leave_year_start' => ['Start of the leave year', 1, 12],
        'off_work_percent' => ['Extra pay for work on a day off', 0, 300],
    ];
    private const RATES = ['basic_rate' => 'Basic', 'hra_rate' => 'HRA', 'pf_rate' => 'PF', 'esi_employee_rate' => 'ESIC of employee',
        'esi_employer_rate' => 'ESIC of employer'];

    public static function rules(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = ['company_name' => $form->text('company_name', 'Company name', true, 60),
                    'employee_prefix' => $form->text('employee_prefix', 'Letters of the employee ID', false, 8),
                    'count_days' => $form->choice('count_days', 'What is a full day', array_keys(Days::COUNTED_BY)),
                    'salary_days' => $form->choice('salary_days', 'Days of a month', array_keys(Payroll::SALARY_DAYS)),
                    'leave_backdated' => (int) ($form->choice('leave_backdated', 'Leave of the first months', ['0', '1'])),
                    'leave_adjusts' => (int) ($form->choice('leave_adjusts', 'Absent days', ['0', '1'])),
                    'leave_adjusts_from' => $form->parsed('leave_adjusts_from', 'First month that uses up leave', Month::parse(...)),
                    'leave_per_month' => $form->parsed('leave_per_month', 'Leave per month', Leaves::parseDays(...)),
                    'leave_carry' => $form->parsed('leave_carry', 'Leave for the next year', Leaves::parseDays(...)),
                    'pf_ceiling' => $form->money('pf_ceiling', 'PF limit'), 'esi_limit' => $form->money('esi_limit', 'ESIC limit')];
                $values['pf_esi_from'] = $form->parsed('pf_esi_from', 'First month with PF and ESIC', Month::parse(...));
                foreach (self::NUMBERS as $key => [$label, $minimum, $maximum]) {
                    $values[$key] = $form->parsed($key, $label, Validation::int(...), true, $minimum, $maximum);
                }
                foreach (self::RATES as $key => $label) {
                    $values[$key] = $form->rate($key, $label);
                }
                $form->check();
                if ($values['half_day_percent'] > $values['full_day_percent']) {
                    throw new ValidationError('A half day cannot need more time than a full day.');
                }
                if (!preg_match('/^[A-Za-z]*$/D', $values['employee_prefix']) || $values['basic_rate'] === 0) {
                    throw new ValidationError('The employee ID starts with letters only, and the basic share cannot be zero.');
                }
                Settings::save($db, Web::actor(), $values);
                Shared::flash('The settings were saved.');
                return Web::redirect('/admin/settings');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return Web::page('admin/settings', 'Settings', ['settings' => Settings::all($db), 'offices' => Offices::all($db)]);
    }

    /** @return array{string, float, float, int} name, latitude, longitude and radius */
    private static function readOffice(): array
    {
        $form = new FormReader();
        $degrees = static fn (string $key, string $label, int $limit): float => (float) $form->parsed($key, $label,
            static fn (string $value): string => preg_match('/^-?[0-9]{1,3}(\.[0-9]{1,15})?$/D', $value) && abs((float) $value) <= $limit
                ? $value : throw new BadValue('is not a number such as 28.5407'));
        $office = [$form->text('name', 'Name of the place', true, 100), $degrees('latitude', 'Latitude', 90),
            $degrees('longitude', 'Longitude', 180), (int) $form->parsed('radius', 'Radius', Validation::int(...), true, 10, 5000)];
        $form->check();
        return $office;
    }

    public static function addOffice(Db $db): Response
    {
        return Web::run(static fn () => Offices::save($db, Web::actor(), null, ...self::readOffice()), 'The place was added.', '/admin/settings');
    }

    public static function editOffice(Db $db, int $id): Response
    {
        if (Request::form('action') === 'delete') {
            return Web::run(static fn () => Offices::delete($db, Web::actor(), $id), 'The place was removed.', '/admin/settings');
        }
        return Web::run(static fn () => Offices::save($db, Web::actor(), $id, ...self::readOffice()), 'The place was saved.', '/admin/settings');
    }

    public static function shifts(Db $db): Response
    {
        return Web::page('admin/shifts', 'Departments and shifts', ['departments' => Shifts::departments($db),
            'list' => Shifts::departmentList($db), 'shifts' => Shifts::all($db)]);
    }

    private static function readShift(FormReader $form): array
    {
        $values = ['name' => $form->text('name', 'Name', true, 30),
            'starts_at' => $form->parsed('starts_at', 'Start', Month::time(...)),
            'ends_at' => $form->parsed('ends_at', 'End', Month::time(...))];
        $form->check();
        return $values;
    }

    private static function departmentName(): string
    {
        $form = new FormReader();
        $name = $form->text('name', 'Department', true, Shifts::DEPARTMENT_LENGTH);
        $form->check();
        return $name;
    }

    public static function addDepartment(Db $db): Response
    {
        return Web::run(static function () use ($db): void {
            Shifts::addDepartment($db, Web::actor(), self::departmentName());
        }, 'The department was added. If it works in shifts, add them below.', '/admin/shifts');
    }

    public static function editDepartment(Db $db, int $id): Response
    {
        if (Request::form('action') === 'delete') {
            return Web::run(static fn () => Shifts::deleteDepartment($db, Web::actor(), $id), 'The department was deleted.', '/admin/shifts');
        }
        return Web::run(static fn () => Shifts::renameDepartment($db, Web::actor(), $id, self::departmentName()),
            'The department was renamed.', '/admin/shifts');
    }

    public static function addShift(Db $db): Response
    {
        return Web::run(static function () use ($db): void {
            $form = new FormReader();
            $department = $form->int('department_id', 'Department') ?? 0;
            Shifts::save($db, Web::actor(), null, ['department_id' => $department] + self::readShift($form));
        }, 'The shift was added.', '/admin/shifts');
    }

    public static function editShift(Db $db, int $id): Response
    {
        return Web::run(static fn () => Shifts::save($db, Web::actor(), $id,
            self::readShift(new FormReader()) + ['active' => (int) Request::has('active')]), 'The shift was saved.', '/admin/shifts');
    }

    public static function admins(Db $db): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static fn () => Accounts::createAdmin($db, Web::actor(), Request::form('username'),
                Request::form('password'), Request::form('password_repeat')), 'The admin was added.', '/admin/admins');
        }
        return Web::page('admin/admins', 'Admins', ['admins' => $db->all('SELECT * FROM admins ORDER BY username')]);
    }

    public static function editAdmin(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): void {
            Accounts::updateAdmin($db, Web::actor(), $id, Request::has('active'), Request::form('new_password'));
            if ($id === Web::user()['id'] && Request::has('active')) {
                Web::logIn($db, Web::ADMIN, $id); // a new password logs out all other devices
            }
        }, 'The admin was saved.', '/admin/admins');
    }

    public static function audit(Db $db): Response
    {
        $text = Shared::searchText();
        $page = Page::ofQuery($db, Audit::search($text));
        foreach ($page->items as $index => $entry) {
            $page->items[$index]['old'] = json_decode($entry['old_value'] ?? '{}', true);
            $page->items[$index]['new'] = json_decode($entry['new_value'] ?? '{}', true);
        }
        return Web::page('admin/audit', 'Audit log', ['page' => $page, 'text' => $text]);
    }

    public static function backup(Db $db): Response
    {
        $file = Store::backUp($db, 'manual');
        Audit::record($db, Web::actor(), 'BACKUP', 'database', basename($file));
        return Response::download($file, basename($file), 'application/octet-stream');
    }
}
