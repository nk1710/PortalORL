<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Services\Files;
use Attendance\Services\Leaves;
use Attendance\Services\MonthNumbers;
use Attendance\Services\Payroll;
use Attendance\Services\SalaryImport;
use Attendance\Services\Settings;
use Attendance\TableForm;
use Attendance\Web;
use Attendance\Branches;
use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\NotFoundError;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Pages of an admin for the monthly salaries. The pages that show a salary bring the open months up to date first. */
final class PayrollPages
{
    public static function index(Db $db): Response
    {
        Payroll::refresh($db);
        return Web::page('admin/salary', 'Salary', ['months' => Payroll::months($db)]);
    }

    /** Takes over the salary sheet of a month. */
    public static function import(Db $db): Response
    {
        $month = Request::form('month');
        return Web::run(static function () use ($db): string {
            $form = new FormReader();
            $month = $form->parsed('month', 'Month', Month::parse(...));
            $form->check();
            $result = AttendancePages::withUpload(
                static fn (string $file): array => SalaryImport::import($db, Web::actor(), $file, $month));
            if ($result['unknown']) {
                Shared::flash('Left out, because no employee has this name or ID in this month: '
                    . implode(', ', $result['unknown']) . '. Please change them on their payslip.', 'warning');
            }
            if ($result['fullMonth']) {
                Shared::flash('Paid for the whole month, because the sheet has a text instead of working days: '
                    . implode(', ', $result['fullMonth']) . '.', 'info');
            }
            if ($result['withoutDays']) {
                Shared::flash('No payable days in the sheet, so the attendance counts: '
                    . implode(', ', $result['withoutDays']) . '.', 'warning');
            }
            return "The salary of {$result['count']} employee(s) was imported for " . Month::name($month) . '.';
        }, '', Month::isValid($month) ? "/admin/salary/$month" : '/admin/salary');
    }

    private static function branch(): string
    {
        $branch = Request::query('branch');
        return Branches::exists($branch) ? $branch : '';
    }

    /** The salary table of a month, and its form. After a mistake, the table shows what was typed. */
    public static function month(Db $db, string $month): Response
    {
        if (Request::method() === 'POST') {
            try {
                self::saveTable($db, $month);
                return Web::redirect("/admin/salary/$month", array_filter(['branch' => self::branch()]));
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        Payroll::refresh($db);
        $state = Payroll::month($db, $month);
        return Web::page('admin/salary_month', 'Salary ' . Month::name($month), ['month' => $month, 'state' => $state,
            'employees' => array_column($db->all('SELECT id, has_pf, has_esi, employment, daily_minutes FROM employees'), null, 'id'),
            'numbers' => MonthNumbers::ofMonth($db, $month), 'holidays' => Files::holidayText($db, $month, self::branch()),
            'settings' => Settings::all($db), 'branch' => self::branch(), 'slips' => Payroll::slips($db, $month, self::branch()),
            'without' => $state ? Payroll::withoutPayslip($db, $month, self::branch()) : [],
            'lastPunch' => Payroll::lastPunch($db, $month), 'isOutdated' => Payroll::isOutdated($db, $month),
            'warnings' => ($state['status'] ?? '') === 'DRAFT' ? Payroll::warnings($db, $month) : []]);
    }

    public static function calculate(Db $db, string $month): Response
    {
        return Web::run(static function () use ($db, $month): void {
            $missing = Payroll::calculate($db, Web::actor(), $month);
            if ($missing) {
                Shared::flash('No salary is entered for: ' . implode(', ', $missing) . '.', 'warning');
            }
        }, 'The salary of ' . Month::name($month) . ' was calculated.', "/admin/salary/$month");
    }

    /** Saves the monthly salaries, days, and PF and ESIC ticks that were changed in the salary table. */
    private static function saveTable(Db $db, string $month): void
    {
        $choices = [];
        foreach (['pf', 'esi'] as $key) {
            foreach (TableForm::ticks($key) as $id => $isOn) {
                $choices[$id]["has_$key"] = (int) $isOn;
            }
        }
        $names = array_column($db->all('SELECT id, name FROM employees'), 'name', 'id');
        $daysOff = TableForm::numbers('off', $names, 'monthly off', Leaves::parseDays(...));
        $holidays = TableForm::numbers('holidays', $names, 'holidays', Leaves::parseDays(...));
        $paidDays = TableForm::numbers('paid', $names, 'paid days', Leaves::parseDays(...));
        $gross = TableForm::numbers('gross', $names, 'monthly gross', Validation::money(...));
        $advances = TableForm::numbers('advance', $names, 'advance', static fn (string $value): int => Validation::money($value, true));
        $empty = array_search(null, $gross, true);
        if ($empty !== false) {
            throw new ValidationError("{$names[$empty]}: the monthly gross is empty.");
        }
        $fixed = Payroll::saveTable($db, Web::actor(), $month, $choices, $daysOff, $gross, $paidDays, $holidays, $advances);
        Shared::flash('The changes were saved, and the salary was calculated again.');
        if ($fixed) {
            Shared::flash('The paid days of these employees were entered by hand, so they stay: ' . implode(', ', $fixed)
                . '. Clear their paid days to count them again.', 'warning');
        }
    }

    public static function finalize(Db $db, string $month): Response
    {
        return Web::run(static fn () => Payroll::finalize($db, Web::actor(), $month),
            'The salary is final. Employees can now see their payslips.', "/admin/salary/$month");
    }

    public static function reopen(Db $db, string $month): Response
    {
        return Web::run(static fn () => Payroll::reopen($db, Web::actor(), $month, Request::form('reason')),
            'The month is open again. Employees cannot see its payslips until it is final.', "/admin/salary/$month");
    }

    public static function export(Db $db, string $month, string $list): Response
    {
        Payroll::refresh($db);
        $branch = self::branch();
        return AttendancePages::excel(Files::salaryList($db, $month, $list, $branch),
            "$list-$month" . ($branch ? "-$branch" : ''));
    }

    public static function allPayslips(Db $db, string $month): Response
    {
        Payroll::refresh($db);
        $slips = Payroll::slips($db, $month, self::branch());
        if (!$slips) {
            throw new NotFoundError('There are no payslips in this month.');
        }
        return Response::download(Files::payslips($slips), "payslips-$month.pdf", 'application/pdf', true);
    }

    public static function payslip(Db $db, int $id): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static function () use ($db, $id): void {
                $form = new FormReader();
                $values = ['addition' => $form->money('addition', 'Addition', false, true) ?? 0,
                    'addition_note' => $form->text('addition_note', 'Reason of the addition', false, 40),
                    'deduction' => $form->money('deduction', 'Deduction', false, true) ?? 0,
                    'deduction_note' => $form->text('deduction_note', 'Reason of the deduction', false, 40)];
                $form->check();
                Payroll::adjust($db, Web::actor(), $id, $values);
            }, 'The payslip was changed.', "/admin/payslips/$id");
        }
        Payroll::refresh($db);
        return Web::page('admin/payslip', 'Payslip', ['slip' => Payroll::slip($db, $id)]);
    }

    public static function manualDays(Db $db, int $id): Response
    {
        $slip = Payroll::slip($db, $id);
        return Web::run(static function () use ($db, $id): void {
            $form = new FormReader();
            $halves = $form->parsed('paid_days', 'The number of paid days', Leaves::parseDays(...), false);
            $form->check();
            Payroll::setManualDays($db, Web::actor(), $id, $halves);
        }, 'The paid days were set.', "/admin/salary/{$slip['month']}");
    }

    public static function payslipPdf(Db $db, int $id): Response
    {
        Payroll::refresh($db);
        $slip = Payroll::slip($db, $id);
        return Response::download(Files::payslips([$slip]), "payslip-{$slip['details']['code']}-{$slip['month']}.pdf",
            'application/pdf', true);
    }
}
