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
use Attendance\Web;
use Attendance\Branches;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\NotFoundError;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Pages of an admin for the monthly salaries. */
final class PayrollPages
{
    public static function index(Db $db): Response
    {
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

    public static function month(Db $db, string $month): Response
    {
        $state = Payroll::month($db, $month);
        return Web::page('admin/salary_month', 'Salary ' . Month::name($month), ['month' => $month, 'state' => $state,
            'employees' => array_column($db->all('SELECT id, has_pf, has_esi FROM employees'), null, 'id'),
            'numbers' => MonthNumbers::ofMonth($db, $month), 'holidays' => Files::holidayText($db, $month, self::branch()),
            'settings' => Settings::all($db), 'branch' => self::branch(), 'slips' => Payroll::slips($db, $month, self::branch()),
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

    /** The days off and the PF and ESIC ticks of the salary table. */
    public static function saveTable(Db $db, string $month): Response
    {
        return Web::run(static function () use ($db, $month): void {
            $ids = static fn (string $key): array => array_map(intval(...), Request::formList($key));
            [$pf, $esi] = [$ids('pf'), $ids('esi')];
            $choices = [];
            foreach ($ids('shown') as $id) {
                $choices[$id] = ['has_pf' => (int) in_array($id, $pf, true), 'has_esi' => (int) in_array($id, $esi, true)];
            }
            $names = array_column($db->all('SELECT id, name FROM employees'), 'name', 'id');
            $daysOff = Web::numbers('off', $names, 'week off', Leaves::parseDays(...));
            $fixed = Payroll::saveTable($db, Web::actor(), $month, $choices, array_intersect_key($daysOff, $choices));
            if ($fixed) {
                Shared::flash('The paid days of these employees were set by hand, so they stay: ' . implode(', ', $fixed)
                    . '. Click the name to change them.', 'warning');
            }
        }, 'The changes were saved, and the salary was calculated again.', "/admin/salary/$month",
            array_filter(['branch' => self::branch()]));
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
        $branch = self::branch();
        return AttendancePages::excel(Files::salaryList($db, $month, $list, $branch),
            "$list-$month" . ($branch ? "-$branch" : ''));
    }

    public static function allPayslips(Db $db, string $month): Response
    {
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
        return Web::page('admin/payslip', 'Payslip', ['slip' => Payroll::slip($db, $id)]);
    }

    public static function manualDays(Db $db, int $id): Response
    {
        $slip = Payroll::slip($db, $id);
        return Web::run(static function () use ($db, $id): void {
            $value = trim(str_replace(',', '.', Request::form('paid_days')));
            $halves = $value === '' ? null : (int) round((float) $value * 2);
            Payroll::setManualDays($db, Web::actor(), $id, $halves);
        }, 'The paid days were set.', "/admin/salary/{$slip['month']}");
    }

    public static function payslipPdf(Db $db, int $id): Response
    {
        $slip = Payroll::slip($db, $id);
        return Response::download(Files::payslips([$slip]), "payslip-{$slip['details']['code']}-{$slip['month']}.pdf",
            'application/pdf', true);
    }
}
