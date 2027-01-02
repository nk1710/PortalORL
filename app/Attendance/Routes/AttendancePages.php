<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Holidays;
use Attendance\Services\Leaves;
use Attendance\Services\Payroll;
use Attendance\Services\Punches;
use Attendance\Services\Settings;
use Attendance\Services\Shifts;
use Attendance\Services\Teams;
use Attendance\Store;
use Attendance\Web;
use MedCare\AppError;
use MedCare\BadValue;
use Attendance\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Spreadsheet\Sheet;
use MedCare\Upload;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Attendance, requests and holidays. Supervisors use some of these pages too, only for their team. */
final class AttendancePages
{
    private const MAX_UPLOAD_MB = 15;

    /** Saves an uploaded Excel or CSV file, gives its path to the function and deletes it again. */
    public static function withUpload(callable $action): mixed
    {
        $upload = Upload::receive('file', self::MAX_UPLOAD_MB);
        if (!in_array($upload->type(), Sheet::FILE_TYPES, true)) {
            throw new ValidationError('Please choose an Excel (.xlsx, .xls) or .csv file.');
        }
        $file = Store::temporaryFile($upload->type());
        try {
            $upload->moveTo($file);
            return $action($file, $upload->name);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public static function dashboard(Db $db): Response
    {
        Payroll::refresh($db);
        $today = Clock::today();
        $yesterday = Clock::addDays($today, -1);
        $employees = array_column($db->all(...Employees::search('', '', 0, 'active')), null, 'id');
        $count = static function (string $day) use ($db): array {
            $counts = [];
            foreach (Days::between($db, $day, $day) as $days) {
                $status = $days[$day]['status'];
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            }
            return $counts;
        };
        return Web::page('admin/dashboard', 'Dashboard', [
            'employees' => count($employees), 'today' => $today, 'yesterday' => $yesterday,
            'counts' => [$today => $count($today), $yesterday => $count($yesterday)],
            'leaves' => Leaves::all($db, null, 'PENDING'), 'corrections' => Corrections::all($db, null, 'PENDING'),
            'remote' => Web::waiting()['punches'], 'withoutSupervisor' => Teams::without($db), 'lastPunch' => Punches::lastOfMachine($db, '2000-01-01', Clock::addDays($today, 2)),
            'withoutLogin' => count(array_filter($employees, static fn (array $row): bool => $row['password_hash'] === null)),
            'withoutDevice' => count(array_filter($employees, static fn (array $row): bool => $row['device_code'] === '')),
            'holidays' => array_slice(Holidays::between($db, $today, Clock::addDays($today, 60)), 0, 4),
            'month' => Payroll::months($db)[0] ?? null,
        ]);
    }

    /** Filters of the month and of the roster. @return array{string, string, int} */
    private static function filters(): array
    {
        $branch = Request::query('branch');
        return [Month::from(Request::query('month')), Branches::exists($branch) ? $branch : '',
            (int) Request::query('department')];
    }

    /** @return array{list<array>, array<int, array>} employees of the month and their days */
    private static function loadMonth(Db $db, string $month, string $branch, int $department): array
    {
        $days = Days::between($db, Month::first($month), Month::last($month));
        $team = Web::team();
        $days = $team === null ? $days : array_intersect_key($days, array_flip($team));
        $employees = array_values(array_filter($db->all(...Employees::search('', $branch, $department, 'all')),
            static fn (array $employee): bool => isset($days[$employee['id']])));
        return [$employees, $days];
    }

    public static function month(Db $db): Response
    {
        [$month, $branch, $department] = self::filters();
        [$employees, $days] = self::loadMonth($db, $month, $branch, $department);
        $settings = Settings::all($db);
        return Web::page('admin/month', 'Attendance', ['month' => $month, 'branch' => $branch, 'department' => $department,
            'departments' => Shifts::departments($db), 'employees' => $employees, 'days' => $days,
            'totals' => Days::monthTotals($db, $month, $days, $settings), 'countsPunches' => $settings['count_days'] === 'PUNCH']);
    }

    public static function export(Db $db): Response
    {
        [$month, $branch, $department] = self::filters();
        [$employees, $days] = self::loadMonth($db, $month, $branch, $department);
        return self::excel(Files::attendance($month, $employees, $days, Days::monthTotals($db, $month, $days, Settings::all($db))),
            "attendance-$month");
    }

    public static function excel(string $file, string $name): Response
    {
        return Response::download($file, "$name.xlsx",
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', true);
    }

    public static function employee(Db $db, int $id): Response
    {
        Web::requireTeam($id);
        $month = Month::from(Request::query('month'));
        $days = Days::between($db, Month::first($month), Month::last($month), $id)[$id] ?? [];
        $day = Request::query('day');
        $punches = [];
        foreach ($db->all('SELECT at FROM punches WHERE employee_id = ? AND at >= ? AND at < ? ORDER BY at',
            [$id, Month::first($month), Clock::addDays(Month::last($month), 1)]) as $punch) {
            $punches[substr($punch['at'], 0, 10)][] = substr($punch['at'], 11);
        }
        return Web::page('admin/employee_month', 'Attendance', ['employee' => Employees::get($db, $id), 'month' => $month,
            'days' => $days, 'day' => isset($days[$day]) ? $day : '', 'punches' => $punches,
            'total' => Days::monthTotals($db, $month, [$id => $days], Settings::all($db))[$id],
            'isFinal' => (Payroll::month($db, $month)['status'] ?? '') === 'FINAL']);
    }

    /** "Work from home" for all days of a month that are not full yet, or removes it again. */
    public static function homeMonth(Db $db, int $id): Response
    {
        $month = Month::from(Request::form('month'));
        return Web::run(static function () use ($db, $id): string {
            $form = new FormReader();
            $month = $form->parsed('month', 'Month', Month::parse(...));
            $form->check();
            if (Request::has('remove')) {
                return Corrections::removeHomeMonth($db, Web::actor(), $id, $month)
                    . ' day(s) of ' . Month::name($month) . ' are no longer "Work from home".';
            }
            return Corrections::setHomeMonth($db, Web::actor(), $id, $month)
                . ' day(s) of ' . Month::name($month) . ' were set to "Work from home".';
        }, '', "/admin/attendance/$id", ['month' => $month]);
    }

    public static function correct(Db $db, int $id): Response
    {
        Web::requireTeam($id);
        return Web::run(static function () use ($db, $id): string {
            $form = new FormReader();
            $day = $form->parsed('day', 'Day', Validation::date(...));
            $status = $form->choice('status', 'What counts', array_map(strval(...), array_keys(Corrections::STATUSES)));
            $in = $form->parsed('in_time', 'In time', Month::time(...), $status === 'TIMES');
            $out = $form->parsed('out_time', 'Out time', Month::time(...), $status === 'TIMES');
            $reason = $form->text('reason', 'Reason', true, 300);
            $form->check();
            Corrections::set($db, Web::actor(), $id, $day, $status, $in, $out, $reason);
            return 'The attendance of ' . Clock::displayDate($day) . ' was changed.';
        }, '', Web::area() . "/attendance/$id", ['month' => Month::from(substr(Request::form('day'), 0, 7))]);
    }

    public static function import(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $result = self::withUpload(static fn (string $file, string $name): array
                    => Punches::import($db, Web::actor(), $file, $name, Request::form('date_order') === 'month'));
                Shared::flash("{$result['added']} new punch(es) imported"
                    . ($result['from'] ? ', from ' . Clock::displayDate($result['from']) . ' to '
                        . Clock::displayDate($result['to']) : '')
                    . ($result['known'] ? ". {$result['known']} were already there" : '') . '.',
                    $result['added'] ? 'success' : 'info');
                foreach ($result['warnings'] as $warning) {
                    Shared::flash($warning, 'warning');
                }
                // The salary of everybody whose attendance is in the file is ready at once.
                return Web::redirect('/admin/import', ['salary' => implode(' ', Payroll::follow($db, $result['months']))]);
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        $made = explode(' ', Request::query('salary'));
        return Web::page('admin/import', 'Import punches', ['imports' => Punches::imports($db),
            'salaries' => array_reverse(array_filter(Payroll::months($db),
                static fn (array $month): bool => in_array($month['month'], $made, true)))]);
    }

    public static function undoImport(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): void {
            Payroll::follow($db, Punches::undo($db, Web::actor(), $id));
        }, 'The punches of this file were removed, and the salary was calculated again.', '/admin/import');
    }

    public static function roster(Db $db): Response
    {
        [, $branch, $department] = self::filters();
        $departments = Shifts::departments($db);
        if (!isset($departments[$department])) {
            $department = (int) $db->value('SELECT department_id FROM employees WHERE left_on IS NULL '
                . 'GROUP BY department_id ORDER BY COUNT(*) DESC') ?: (int) array_key_first($departments);
        }
        try {
            $day = Validation::date(Request::query('week') ?: Clock::today());
        } catch (BadValue) {
            $day = Clock::today();
        }
        $from = (new \DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d');
        $to = Clock::addDays($from, 6);
        $employees = $db->all(...Employees::search('', $branch, $department, 'active'));
        $read = static function (string $from, string $to) use ($db): array {
            $plan = [];
            foreach ($db->all('SELECT * FROM roster WHERE day BETWEEN ? AND ?', [$from, $to]) as $row) {
                $plan[$row['employee_id']][$row['day']] = $row['shift_id'] === null ? 'off' : (string) $row['shift_id'];
            }
            return $plan;
        };
        if (Request::method() === 'POST') {
            return Web::run(static function () use ($db, $employees, $from, $to, $read): void {
                $isCopy = Request::has('copy');
                $before = $isCopy ? $read(Clock::addDays($from, -7), Clock::addDays($to, -7)) : [];
                $sent = is_array($_POST['plan'] ?? null) ? $_POST['plan'] : [];
                $plan = [];
                foreach ($employees as ['id' => $id]) {
                    for ($day = $from; $day <= $to; $day = Clock::addDays($day, 1)) {
                        $value = $isCopy ? ($before[$id][Clock::addDays($day, -7)] ?? '') : ($sent[$id][$day] ?? '');
                        $plan[$id][$day] = is_string($value) ? $value : '';
                    }
                }
                Shifts::saveRoster($db, Web::actor(), $plan, $from, $to);
            }, 'The roster was saved.', '/admin/roster', ['week' => $from, 'branch' => $branch, 'department' => $department]);
        }
        return Web::page('admin/roster', 'Roster', ['from' => $from, 'branch' => $branch, 'department' => $department,
            'departments' => $departments, 'employees' => $employees, 'plan' => $read($from, $to), 'shifts' => Shifts::all($db),
            'holidays' => array_column(Holidays::between($db, $from, $to), 'name', 'day')]);
    }

    // --- Requests ------------------------------------------------------------------------

    public static function requests(Db $db): Response
    {
        $isOpen = Request::query('show') !== 'all';
        $leaves = Leaves::all($db, null, $isOpen ? 'PENDING' : null, team: Web::team());
        $balances = [];
        foreach ($leaves as $leave) {
            $balances[$leave['employee_id']] ??= Leaves::balance($db, Employees::get($db, $leave['employee_id']));
        }
        return Web::page('admin/requests', 'Requests', ['isOpen' => $isOpen, 'leaves' => $leaves, 'balances' => $balances,
            'corrections' => Corrections::all($db, null, $isOpen ? 'PENDING' : null, team: Web::team()),
            'employees' => array_filter($db->all(...Employees::search('', '', 0, 'active')),
                static fn (array $employee): bool => Web::team() === null || in_array($employee['id'], Web::team(), true))]);
    }

    private static function decide(callable $decide, int $id): Response
    {
        $approve = Request::form('decision') === 'approve';
        return Web::run(static fn () => $decide($id, $approve, mb_substr(Validation::squash(Request::form('note')), 0, 300)),
            $approve ? 'The request was approved.' : 'The request was rejected.', Web::area() . '/requests',
            ['show' => Request::form('show') === 'all' ? 'all' : '']);
    }

    public static function decideLeave(Db $db, int $id): Response
    {
        Web::requireTeam(Leaves::owner($db, $id));
        return self::decide(static fn (int $id, bool $approve, string $note)
            => Leaves::decide($db, Web::actor(), $id, $approve, $note), $id);
    }

    public static function decideRegularization(Db $db, int $id): Response
    {
        Web::requireTeam(Corrections::owner($db, $id));
        return self::decide(static fn (int $id, bool $approve, string $note)
            => Corrections::decide($db, Web::actor(), $id, $approve, $note), $id);
    }

    /** Leave that is entered for an employee, for example after a phone call. */
    public static function addLeave(Db $db): Response
    {
        return Web::run(static function () use ($db): void {
            $form = new FormReader();
            $employee = $form->int('employee_id', 'Employee');
            $values = MyPages::readLeave($form);
            $form->check();
            Web::requireTeam($employee);
            Leaves::request($db, Web::actor(), $employee, $values, true);
        }, 'The leave was entered and approved.', Web::area() . '/requests', ['show' => 'all']);
    }

    // --- Holidays -------------------------------------------------------------------------

    public static function holidays(Db $db): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static function () use ($db): void {
                $form = new FormReader();
                $holiday = ['day' => $form->parsed('day', 'Date', Validation::date(...)),
                    'name' => $form->text('name', 'Holiday', true, 100),
                    'branch' => $form->choice('branch', 'Branch', ['', ...array_keys(Branches::ALL)])];
                $form->check();
                if (!Holidays::add($db, Web::actor(), [$holiday])) {
                    throw new ValidationError('There is already a holiday on this day.');
                }
            }, 'The holiday was added.', '/admin/holidays');
        }
        $year = (int) substr(Clock::today(), 0, 4);
        return Web::page('admin/holidays', 'Holidays',
            ['holidays' => Holidays::between($db, ($year - 1) . '-01-01', ($year + 1) . '-12-31')]);
    }

    public static function importHolidays(Db $db): Response
    {
        return Web::run(static fn (): string => self::withUpload(static function (string $file) use ($db): string {
            $holidays = Holidays::read($file);
            $added = Holidays::add($db, Web::actor(), $holidays);
            return "$added holiday(s) added." . ($added < count($holidays) ? ' The others were already in the list.' : '');
        }), '', '/admin/holidays');
    }

    public static function deleteHoliday(Db $db, int $id): Response
    {
        return Web::run(static fn () => Holidays::delete($db, Web::actor(), $id), 'The holiday was removed.', '/admin/holidays');
    }
}
