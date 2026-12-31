<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Branches;
use Attendance\Month;
use Attendance\Services\Files;
use Attendance\Services\LeaveRegister;
use Attendance\Services\Leaves;
use Attendance\Services\Payroll;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\TableForm;
use Attendance\Web;
use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Pages of an admin for the leave register: a year of everybody, and the numbers of one month. */
final class LeavePages
{
    /** @return array{string, int} branch and department */
    private static function filters(): array
    {
        $branch = Request::query('branch');
        return [Branches::exists($branch) ? $branch : '', (int) Request::query('department')];
    }

    private static function chosenYear(string $value): int
    {
        $current = (int) substr(Month::current(), 0, 4);
        return $value === '' ? $current : max(LeaveRegister::FIRST_YEAR, min((int) $value, $current));
    }

    public static function year(Db $db): Response
    {
        Payroll::refresh($db); // absences use up leave
        [$branch, $department] = self::filters();
        $year = self::chosenYear(Request::query('year'));
        return Web::page('admin/leave_year', 'Leave register', ['year' => $year, 'branch' => $branch, 'department' => $department,
            'departments' => Shifts::departments($db), 'settings' => Settings::all($db),
            'rows' => LeaveRegister::year($db, $year, $branch, $department)]);
    }

    public static function export(Db $db): Response
    {
        Payroll::refresh($db);
        $year = self::chosenYear(Request::query('year'));
        return AttendancePages::excel(Files::leaveRegister($year, LeaveRegister::year($db, $year, ...self::filters())),
            "leave-register-$year");
    }

    /** The leave of one month: what everybody has, and what was taken. */
    public static function month(Db $db, string $month): Response
    {
        [$branch, $department] = self::filters();
        if ($month > Month::current()) {
            return Web::redirect('/admin/leave/' . Month::current());
        }
        if (Request::method() !== 'POST') {
            Payroll::refresh($db);
        }
        $settings = Settings::all($db);
        $rows = LeaveRegister::month($db, $month, $branch, $department);
        if (Request::method() === 'POST') {
            try {
                self::saveMonth($db, $month, $rows);
                return Web::redirect("/admin/leave/$month", ['branch' => $branch, 'department' => $department ?: '']);
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return Web::page('admin/leave_month', 'Leave of ' . Month::name($month), ['month' => $month, 'branch' => $branch,
            'department' => $department, 'departments' => Shifts::departments($db), 'rows' => $rows,
            'adjusts' => $settings['leave_adjusts'] && $month >= $settings['leave_adjusts_from'],
            'status' => Payroll::month($db, $month)['status'] ?? '']);
    }

    private static function saveMonth(Db $db, string $month, array $rows): void
    {
        $names = [];
        foreach ($rows as ['employee' => $employee]) {
            $names[$employee['id']] = $employee['name'];
        }
        $entries = [];
        foreach (['has' => Leaves::parseBalance(...), 'taken' => Leaves::parseDays(...)] as $key => $parser) {
            foreach (TableForm::numbers($key, $names, $key === 'has' ? 'the leave' : 'the leave taken', $parser) as $id => $value) {
                $entries[$id][$key] = $value;
            }
        }
        $result = LeaveRegister::saveMonth($db, Web::actor(), $month, $entries);
        if ($result['fixed']) {
            Shared::flash('The paid days of these employees were set by hand, so their salary stays: '
                . implode(', ', $result['fixed']) . '.', 'warning');
        }
        Shared::flash($result['count'] ? "The leave of {$result['count']} employee(s) was changed." : 'Nothing was changed.',
            $result['count'] ? 'success' : 'info');
    }

    /** Takes over the leave register of a year from Excel. */
    public static function import(Db $db): Response
    {
        $year = self::chosenYear(Request::form('year'));
        return Web::run(static function () use ($db, $year): string {
            $result = AttendancePages::withUpload(
                static fn (string $file): array => LeaveRegister::import($db, Web::actor(), $file, $year));
            if ($result['unknown']) {
                Shared::flash('Left out, because no employee has this name or ID: ' . implode(', ', $result['unknown']) . '.', 'warning');
            }
            foreach ($result['notes'] as $note) {
                Shared::flash($note, 'warning');
            }
            return "The leave register $year of {$result['count']} employee(s) was imported.";
        }, '', '/admin/leave', ['year' => (string) $year]);
    }

    /** Sets the balance of one month from a list with employee IDs. */
    public static function importBalances(Db $db): Response
    {
        return Web::run(static function () use ($db): string {
            $form = new FormReader();
            $month = $form->parsed('month', 'Balance of the month', Month::parse(...));
            $form->check();
            $count = AttendancePages::withUpload(
                static fn (string $file): int => LeaveRegister::importBalances($db, Web::actor(), $file, $month));
            return "The leave balance of $count employee(s) was set for " . Month::name($month) . '.';
        }, '', '/admin/leave');
    }
}
