<?php
declare(strict_types=1);

namespace Attendance;

use Attendance\Routes\AdvancePages;
use Attendance\Routes\AttendancePages;
use Attendance\Routes\EmployeePages;
use Attendance\Routes\LeavePages;
use Attendance\Routes\Login;
use Attendance\Routes\MasterPages;
use Attendance\Routes\MyPages;
use Attendance\Routes\PayrollPages;
use Attendance\Routes\PunchPages;
use Attendance\Routes\SettingsPages;
use Attendance\Routes\TeamPages;
use Attendance\Services\Accounts;
use Attendance\Services\Selfies;
use MedCare\AppError;
use MedCare\Db;
use MedCare\HttpError;
use MedCare\NotFoundError;
use MedCare\Web as Shared;
use Portal\Log;
use Portal\Request;
use Portal\Response;

/**
 * Attendance, leave and salary: /attendance/admin for admins, /attendance/my for employees and /attendance/team for
 * supervisors. The functions behind /team check with Web::requireTeam() and Web::team() whose data it is.
 */
final class App
{
    public const NAME = 'Attendance & salary';

    private const PUBLIC = '';

    /** [methods, address, who may use it, function]. Functions get the database and the {parts}. */
    private const ROUTES = [
        ['GET', '/', self::PUBLIC, [Login::class, 'start']],
        ['GET POST', '/setup', self::PUBLIC, [Login::class, 'setup']],
        ['GET POST', '/login', self::PUBLIC, [Login::class, 'employee']],
        ['GET POST', '/admin/login', self::PUBLIC, [Login::class, 'admin']],
        ['POST', '/logout', self::PUBLIC, [Login::class, 'logOut']],

        ['GET', '/my', Web::EMPLOYEE, [MyPages::class, 'home']],
        ['GET POST', '/my/mark', Web::EMPLOYEE, [PunchPages::class, 'mark']],
        ['GET', '/my/attendance', Web::EMPLOYEE, [MyPages::class, 'attendance']],
        ['GET POST', '/my/regularize', Web::EMPLOYEE, [MyPages::class, 'regularize']],
        ['POST', '/my/regularize/{id}/cancel', Web::EMPLOYEE, [MyPages::class, 'cancelRegularization']],
        ['GET POST', '/my/leave', Web::EMPLOYEE, [MyPages::class, 'leave']],
        ['POST', '/my/leave/{id}/cancel', Web::EMPLOYEE, [MyPages::class, 'cancelLeave']],
        ['GET', '/my/holidays', Web::EMPLOYEE, [MyPages::class, 'holidays']],
        ['GET', '/my/payslips', Web::EMPLOYEE, [MyPages::class, 'payslips']],
        ['GET', '/my/payslips/{id}', Web::EMPLOYEE, [MyPages::class, 'payslip']],
        ['GET', '/my/profile', Web::EMPLOYEE, [MyPages::class, 'profile']],
        ['GET POST', '/my/password', Web::EMPLOYEE, [MyPages::class, 'password']],
        ['GET POST', '/my/start', Web::EMPLOYEE, [MyPages::class, 'start']],

        ['GET', '/team', Web::SUPERVISOR, [TeamPages::class, 'home']],
        ['GET', '/team/attendance', Web::SUPERVISOR, [AttendancePages::class, 'month']],
        ['GET', '/team/attendance/{id}', Web::SUPERVISOR, [AttendancePages::class, 'employee']],
        ['POST', '/team/attendance/{id}/correct', Web::SUPERVISOR, [AttendancePages::class, 'correct']],
        ['GET', '/team/punches', Web::SUPERVISOR, [PunchPages::class, 'index']],
        ['POST', '/team/punches/decide', Web::SUPERVISOR, [PunchPages::class, 'decide']],
        ['GET', '/team/selfies/{id}', Web::SUPERVISOR, [PunchPages::class, 'selfie']],
        ['GET', '/team/requests', Web::SUPERVISOR, [AttendancePages::class, 'requests']],
        ['POST', '/team/requests/leave/{id}', Web::SUPERVISOR, [AttendancePages::class, 'decideLeave']],
        ['POST', '/team/requests/regularization/{id}', Web::SUPERVISOR, [AttendancePages::class, 'decideRegularization']],
        ['POST', '/team/requests/new', Web::SUPERVISOR, [AttendancePages::class, 'addLeave']],

        ['GET', '/admin', Web::ADMIN, [AttendancePages::class, 'dashboard']],
        ['GET', '/admin/attendance', Web::ADMIN, [AttendancePages::class, 'month']],
        ['GET', '/admin/attendance/export', Web::ADMIN, [AttendancePages::class, 'export']],
        ['GET', '/admin/attendance/{id}', Web::ADMIN, [AttendancePages::class, 'employee']],
        ['POST', '/admin/attendance/{id}/correct', Web::ADMIN, [AttendancePages::class, 'correct']],
        ['POST', '/admin/attendance/{id}/home', Web::ADMIN, [AttendancePages::class, 'homeMonth']],
        ['GET', '/admin/punches', Web::ADMIN, [PunchPages::class, 'index']],
        ['GET', '/admin/punches/export', Web::ADMIN, [PunchPages::class, 'export']],
        ['POST', '/admin/punches/decide', Web::ADMIN, [PunchPages::class, 'decide']],
        ['GET', '/admin/selfies/{id}', Web::ADMIN, [PunchPages::class, 'selfie']],
        ['GET POST', '/admin/import', Web::ADMIN, [AttendancePages::class, 'import']],
        ['POST', '/admin/import/{id}/undo', Web::ADMIN, [AttendancePages::class, 'undoImport']],
        ['GET POST', '/admin/roster', Web::ADMIN, [AttendancePages::class, 'roster']],
        ['GET', '/admin/requests', Web::ADMIN, [AttendancePages::class, 'requests']],
        ['POST', '/admin/requests/leave/{id}', Web::ADMIN, [AttendancePages::class, 'decideLeave']],
        ['POST', '/admin/requests/regularization/{id}', Web::ADMIN, [AttendancePages::class, 'decideRegularization']],
        ['POST', '/admin/requests/new', Web::ADMIN, [AttendancePages::class, 'addLeave']],
        ['GET POST', '/admin/holidays', Web::ADMIN, [AttendancePages::class, 'holidays']],
        ['POST', '/admin/holidays/import', Web::ADMIN, [AttendancePages::class, 'importHolidays']],
        ['POST', '/admin/holidays/{id}/delete', Web::ADMIN, [AttendancePages::class, 'deleteHoliday']],

        ['GET', '/admin/employees', Web::ADMIN, [EmployeePages::class, 'index']],
        ['GET POST', '/admin/employees/new', Web::ADMIN, [EmployeePages::class, 'create']],
        ['GET POST', '/admin/employees/import', Web::ADMIN, [EmployeePages::class, 'import']],
        ['GET', '/admin/employees/sample', Web::ADMIN, [EmployeePages::class, 'sample']],
        ['POST', '/admin/employees/logins', Web::ADMIN, [EmployeePages::class, 'createLogins']],
        ['GET POST', '/admin/employees/{id}', Web::ADMIN, [EmployeePages::class, 'edit']],
        ['POST', '/admin/employees/{id}/salary', Web::ADMIN, [EmployeePages::class, 'salary']],
        ['POST', '/admin/employees/{id}/login', Web::ADMIN, [EmployeePages::class, 'resetLogin']],

        ['GET POST', '/admin/supervisors', Web::ADMIN, [TeamPages::class, 'supervisors']],

        ['GET', '/admin/master', Web::ADMIN, [MasterPages::class, 'index']],
        ['GET', '/admin/master/export', Web::ADMIN, [MasterPages::class, 'export']],
        ['GET POST', '/admin/master/import', Web::ADMIN, [MasterPages::class, 'import']],
        ['GET', '/admin/master/{id}', Web::ADMIN, [MasterPages::class, 'profile']],
        ['POST', '/admin/master/{id}/documents', Web::ADMIN, [MasterPages::class, 'addDocuments']],
        ['GET', '/admin/documents/{id}', Web::ADMIN, [MasterPages::class, 'document']],
        ['POST', '/admin/documents/{id}/delete', Web::ADMIN, [MasterPages::class, 'deleteDocument']],

        ['GET', '/admin/leave', Web::ADMIN, [LeavePages::class, 'year']],
        ['GET', '/admin/leave/export', Web::ADMIN, [LeavePages::class, 'export']],
        ['POST', '/admin/leave/import', Web::ADMIN, [LeavePages::class, 'import']],
        ['POST', '/admin/leave/balances', Web::ADMIN, [LeavePages::class, 'importBalances']],
        ['GET POST', '/admin/leave/{month}', Web::ADMIN, [LeavePages::class, 'month']],

        ['GET POST', '/admin/advances', Web::ADMIN, [AdvancePages::class, 'index']],
        ['GET', '/admin/advances/export', Web::ADMIN, [AdvancePages::class, 'export']],
        ['GET POST', '/admin/advances/{id}', Web::ADMIN, [AdvancePages::class, 'edit']],
        ['POST', '/admin/advances/{id}/delete', Web::ADMIN, [AdvancePages::class, 'delete']],

        ['GET', '/admin/salary', Web::ADMIN, [PayrollPages::class, 'index']],
        ['POST', '/admin/salary/import', Web::ADMIN, [PayrollPages::class, 'import']],
        ['GET POST', '/admin/salary/{month}', Web::ADMIN, [PayrollPages::class, 'month']],
        ['POST', '/admin/salary/{month}/calculate', Web::ADMIN, [PayrollPages::class, 'calculate']],
        ['POST', '/admin/salary/{month}/finalize', Web::ADMIN, [PayrollPages::class, 'finalize']],
        ['POST', '/admin/salary/{month}/reopen', Web::ADMIN, [PayrollPages::class, 'reopen']],
        ['GET', '/admin/salary/{month}/export/{name}', Web::ADMIN, [PayrollPages::class, 'export']],
        ['GET', '/admin/salary/{month}/payslips', Web::ADMIN, [PayrollPages::class, 'allPayslips']],
        ['GET POST', '/admin/payslips/{id}', Web::ADMIN, [PayrollPages::class, 'payslip']],
        ['POST', '/admin/payslips/{id}/days', Web::ADMIN, [PayrollPages::class, 'manualDays']],
        ['GET', '/admin/payslips/{id}/pdf', Web::ADMIN, [PayrollPages::class, 'payslipPdf']],

        ['GET POST', '/admin/settings', Web::ADMIN, [SettingsPages::class, 'rules']],
        ['POST', '/admin/offices/new', Web::ADMIN, [SettingsPages::class, 'addOffice']],
        ['POST', '/admin/offices/{id}', Web::ADMIN, [SettingsPages::class, 'editOffice']],
        ['GET', '/admin/shifts', Web::ADMIN, [SettingsPages::class, 'shifts']],
        ['POST', '/admin/shifts/department', Web::ADMIN, [SettingsPages::class, 'addDepartment']],
        ['POST', '/admin/shifts/department/{id}', Web::ADMIN, [SettingsPages::class, 'editDepartment']],
        ['POST', '/admin/shifts/new', Web::ADMIN, [SettingsPages::class, 'addShift']],
        ['POST', '/admin/shifts/{id}', Web::ADMIN, [SettingsPages::class, 'editShift']],
        ['GET POST', '/admin/admins', Web::ADMIN, [SettingsPages::class, 'admins']],
        ['POST', '/admin/admins/{id}', Web::ADMIN, [SettingsPages::class, 'editAdmin']],
        ['GET', '/admin/audit', Web::ADMIN, [SettingsPages::class, 'audit']],
        ['GET', '/admin/backup', Web::ADMIN, [SettingsPages::class, 'backup']],
    ];
    private const PARTS = ['{id}' => '([0-9]{1,15})', '{month}' => '(20[0-9]{2}-(?:0[1-9]|1[0-2]))', '{name}' => '([a-z]{1,20})'];

    private static string $currentPath = '/';

    public static function currentPath(): string
    {
        return self::$currentPath;
    }

    public static function handle(string $path): Response
    {
        self::$currentPath = $path;
        $db = Store::open();
        Web::startSession();
        Web::loadUser($db);
        try {
            return self::dispatch($db, $path);
        } catch (HttpError $error) {
            return self::problem($error->status, $error->title, [$error->getMessage()]);
        } catch (NotFoundError $error) {
            return self::problem(404, 'Not found', $error->errors);
        } catch (AppError $error) {
            return self::problem(400, 'Not possible', $error->errors);
        }
    }

    private static function dispatch(Db $db, string $path): Response
    {
        if (Request::isTooLarge()) {
            throw new HttpError(413, 'File too large', 'The file is too large for the server.');
        }
        [$access, $function, $parts] = self::find($path);
        $login = str_starts_with($path, '/admin') ? '/admin/login' : '/login';
        if (Request::method() !== 'GET' && !Shared::hasValidCsrfToken()) {
            if (Web::user() !== null) {
                throw new HttpError(400, 'Page expired', 'This page has expired. Please go back, reload it and try again.');
            }
            Shared::flash('This page was open for too long. Please try again.', 'warning');
            return Web::redirect($login);
        }
        if (!Accounts::isSetupDone($db)) {
            return $function === [Login::class, 'setup'] ? Login::setup($db) : Web::redirect('/setup');
        }
        if ($access !== self::PUBLIC) {
            $isAllowed = match ($access) {
                Web::ADMIN => Web::isAdmin(),
                Web::SUPERVISOR => Web::isEmployee() && Web::isSupervisor(),
                Web::EMPLOYEE => Web::isEmployee(),
            };
            if (!$isAllowed) {
                // A logged-in employee learns nothing about the pages of the admins, and the other way round.
                return Web::user() === null ? Web::redirect($login)
                    : throw new HttpError(403, 'Not allowed', 'You cannot open this page with this login.');
            }
            $step = Web::firstStep();
            if ($step !== null && $path !== $step) {
                return Web::redirect($step);
            }
            self::backUpToday($db);
        }
        return $function($db, ...$parts);
    }

    /** @return array{string, array{class-string, string}, list<int|string>} */
    private static function find(string $path): array
    {
        $pathExists = false;
        foreach (self::ROUTES as [$methods, $address, $access, $function]) {
            $pattern = '#^' . strtr(preg_quote($address, '#'), array_combine(
                array_map(static fn (string $part): string => preg_quote($part, '#'), array_keys(self::PARTS)),
                self::PARTS)) . '$#D';
            if (!preg_match($pattern, $path, $match)) {
                continue;
            }
            $pathExists = true;
            if (in_array(Request::method(), explode(' ', $methods), true)) {
                return [$access, $function, array_map(static fn (string $part): int|string
                    => ctype_digit($part) ? (int) $part : $part, array_slice($match, 1))];
            }
        }
        throw $pathExists
            ? new HttpError(405, 'Not possible', 'This action is not possible from here.') : HttpError::notFound();
    }

    /** The first visit of a day makes the daily backup. A failure must not stop the work. */
    private static function backUpToday(Db $db): void
    {
        try {
            if (Store::backUpDaily($db)) {
                Selfies::deleteOld($db);
            }
        } catch (\Throwable $error) {
            Log::error($error);
            if (Web::isAdmin() && Request::method() === 'GET') {
                Shared::flash('The daily backup could not be made. Please check the free space of the hosting.', 'warning');
            }
        }
    }

    private static function problem(int $status, string $title, array $messages): Response
    {
        return Web::page('problem', $title, ['title' => $title, 'messages' => $messages], $status);
    }
}
