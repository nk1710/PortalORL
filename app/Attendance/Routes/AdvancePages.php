<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Services\Advances;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Payroll;
use Attendance\Web;
use MedCare\AppError;
use MedCare\Clock;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Validation;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Pages of an admin for the advance register. The salaries are brought up to date first, because they deduct the advances. */
final class AdvancePages
{
    /** @return array{string, bool} search text, and whether only advances with an open rest are shown */
    private static function filters(): array
    {
        return [Shared::searchText(), Request::query('status') === 'open'];
    }

    /** Values of the form, for a new advance and for a changed one. */
    private static function read(FormReader $form): array
    {
        $values = ['day' => $form->parsed('day', 'Date', Validation::date(...)) ?? '',
            'amount' => $form->money('amount', 'Advance') ?? 0,
            'monthly' => $form->money('monthly', 'Deduct per month', false),
            'from_month' => $form->parsed('from_month', 'Deduct from', Month::parse(...), false),
            'reason' => $form->text('reason', 'Reason', true, Advances::REASON_LENGTH)];
        $values['from_month'] ??= substr($values['day'], 0, 7);
        return $values;
    }

    public static function index(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $employee = $form->int('employee_id', 'Employee', true, 1) ?? 0;
                $values = self::read($form);
                $form->check();
                Advances::create($db, Web::actor(), $employee, $values);
                Shared::flash('The advance was added. It is deducted from the salary by itself.');
                return Web::redirect('/admin/advances');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        Payroll::refresh($db);
        [$text, $isOpenOnly] = self::filters();
        return Web::page('admin/advances', 'Advance register', ['text' => $text, 'isOpenOnly' => $isOpenOnly,
            'rows' => Advances::all($db, $text, $isOpenOnly), 'today' => Clock::today(),
            'employees' => $db->all(...Employees::search('', '', 0, 'active'))]);
    }

    public static function export(Db $db): Response
    {
        Payroll::refresh($db);
        return AttendancePages::excel(Files::advances(Advances::all($db, ...self::filters())), 'advance-register-' . Clock::today());
    }

    public static function edit(Db $db, int $id): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = self::read($form);
                $form->check();
                Advances::change($db, Web::actor(), $id, $values);
                Shared::flash('The advance was changed.');
                return Web::redirect('/admin/advances');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        Payroll::refresh($db);
        $advance = Advances::get($db, $id);
        return Web::page('admin/advance', 'Advance', ['advance' => $advance,
            'deductions' => Advances::deductions($db, $advance['employee_id'])]);
    }

    public static function delete(Db $db, int $id): Response
    {
        return Web::run(static fn () => Advances::change($db, Web::actor(), $id, null), 'The advance was deleted.', '/admin/advances');
    }
}
