<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Month;
use Attendance\Services\Accounts;
use Attendance\Services\Corrections;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Holidays;
use Attendance\Services\Leaves;
use Attendance\Services\Payroll;
use Attendance\Services\Settings;
use Attendance\Services\Teams;
use Attendance\Web;
use MedCare\AppError;
use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\NotFoundError;
use MedCare\Validation;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/**
 * Pages of an employee. The employee always comes from the session and never from the
 * address, so nobody can open the data of somebody else.
 */
final class MyPages
{
    private static function id(): int
    {
        return Web::user()['id'];
    }

    public static function home(Db $db): Response
    {
        $id = self::id();
        $today = Clock::today();
        $month = Month::current();
        $week = Days::between($db, $today, Clock::addDays($today, 6), $id)[$id] ?? [];
        $days = Days::between($db, Month::first($month), Month::last($month), $id)[$id] ?? [];
        $settings = Settings::all($db);
        $total = Days::monthTotals($db, $month, [$id => $days], $settings)[$id];
        return Web::page('my/home', 'Home', [
            'employee' => Employees::get($db, $id), 'week' => $week, 'month' => $month, 'total' => $total,
            'unpaid' => $settings['count_days'] === 'TIME' ? $total['missing'] : 0,
            'balance' => Leaves::balance($db, Web::user()),
            'holidays' => array_slice(Holidays::between($db, $today, Clock::addDays($today, 120), Web::user()['branch']), 0, 4),
            'supervisor' => Teams::decider($db, Web::user()),
            'open' => count(Leaves::all($db, $id, 'PENDING')) + count(Corrections::all($db, $id, 'PENDING')),
        ]);
    }

    public static function attendance(Db $db): Response
    {
        $month = Month::from(Request::query('month'));
        $days = Days::between($db, Month::first($month), Month::last($month), self::id())[self::id()] ?? [];
        return Web::page('my/attendance', 'My attendance', [
            'month' => $month, 'days' => $days,
            'total' => Days::monthTotals($db, $month, [self::id() => $days], Settings::all($db))[self::id()],
            'isFinal' => (Payroll::month($db, $month)['status'] ?? '') === 'FINAL',
        ]);
    }

    public static function regularize(Db $db): Response
    {
        if (Request::method() === 'POST') {
            $form = new FormReader();
            $day = $form->parsed('day', 'Day', Validation::date(...));
            $in = $form->parsed('in_time', 'In time', Month::time(...));
            $out = $form->parsed('out_time', 'Out time', Month::time(...));
            $reason = $form->text('reason', 'Reason', true, 300);
            try {
                $form->check();
                Corrections::request($db, Web::actor(), self::id(), $day, $in, $out, $reason);
                Shared::flash('Your request was sent to ' . Teams::decider($db, Web::user()) . '.');
                return Web::redirect('/my/regularize');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        $day = Request::form('day') ?: Request::query('day');
        $result = preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $day) && strtotime($day)
            ? (Days::between($db, $day, $day, self::id())[self::id()][$day] ?? null) : null;
        return Web::page('my/regularize', 'Regularize attendance', ['day' => $day, 'result' => $result,
            'requests' => Corrections::all($db, self::id(), null, 50)]);
    }

    public static function cancelRegularization(Db $db, int $id): Response
    {
        return Web::run(static fn () => Corrections::cancel($db, Web::actor(), self::id(), $id),
            'The request was cancelled.', '/my/regularize');
    }

    /** Values of the leave form, also used by the admin. */
    public static function readLeave(FormReader $form): array
    {
        $from = $form->parsed('from_day', 'First day', Validation::date(...));
        $to = $form->parsed('to_day', 'Last day', Validation::date(...), false) ?? $from;
        return ['kind' => $form->choice('kind', 'Kind of leave', array_keys(Leaves::KINDS)), 'from_day' => $from,
            'to_day' => $to, 'half_day' => Request::has('half_day'), 'reason' => $form->text('reason', 'Reason', true, 300)];
    }

    public static function leave(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = self::readLeave($form);
                $form->check();
                Leaves::request($db, Web::actor(), self::id(), $values);
                Shared::flash('Your leave request was sent to ' . Teams::decider($db, Web::user()) . '.');
                return Web::redirect('/my/leave');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return Web::page('my/leave', 'Leave', ['balance' => Leaves::balance($db, Web::user()),
            'requests' => Leaves::all($db, self::id(), null, 50), 'settings' => Settings::all($db),
            'eligible' => Month::add(substr(Web::user()['joined_on'], 0, 7), Settings::all($db)['leave_wait_months'])]);
    }

    public static function cancelLeave(Db $db, int $id): Response
    {
        return Web::run(static fn () => Leaves::cancel($db, Web::actor(), self::id(), $id),
            'The request was cancelled.', '/my/leave');
    }

    public static function holidays(Db $db): Response
    {
        $year = substr(Clock::today(), 0, 4);
        return Web::page('my/holidays', 'Holidays', ['holidays' => Holidays::between($db, "$year-01-01",
            ((int) $year + 1) . '-12-31', Web::user()['branch'])]);
    }

    /** Everybody can guess a first name, so money is only shown after the password was changed. */
    private static function hasOwnPassword(): bool
    {
        return !Web::user()['must_change_password'];
    }

    public static function payslips(Db $db): Response
    {
        if (!self::hasOwnPassword()) {
            Shared::flash('Please choose your own password first. Then you can see your payslips.', 'info');
            return Web::redirect('/my/password');
        }
        return Web::page('my/payslips', 'Payslips', ['slips' => Payroll::slipsOf($db, self::id())]);
    }

    public static function payslip(Db $db, int $id): Response
    {
        if (!self::hasOwnPassword()) {
            return Web::redirect('/my/payslips');
        }
        $slip = Payroll::slip($db, $id);
        if ($slip['employee_id'] !== self::id() || $slip['status'] !== 'FINAL') {
            throw new NotFoundError('Payslip not found.');
        }
        return Response::download(Files::payslips([$slip]), "payslip-{$slip['details']['code']}-{$slip['month']}.pdf",
            'application/pdf', true);
    }

    public static function profile(Db $db): Response
    {
        return Web::page('my/profile', 'My details', ['employee' => Employees::get($db, self::id()),
            'supervisor' => Teams::decider($db, Web::user()), 'showsBank' => self::hasOwnPassword()]);
    }

    /** The first login of somebody whose mobile number nobody has entered. */
    public static function start(Db $db): Response
    {
        if (Web::user()['phone'] !== '') {
            return Web::redirect('/my');
        }
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $phone = $form->parsed('phone', 'Mobile number', static function (string $value): string {
                    $phone = Validation::phone($value);
                    return $phone[0] >= '6' ? $phone : throw new BadValue('must be an Indian mobile number');
                });
                $form->check();
                Accounts::complete($db, Web::actor(), Web::user(), $phone, Request::form('password'), Request::form('password_repeat'));
                Web::logIn($db, Web::EMPLOYEE, self::id());
                Shared::flash("Everything is saved. From now on, log in with your mobile number $phone and your password.");
                return Web::redirect('/my');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return Web::page('my/start', 'Complete your login', ['needsPassword' => !self::hasOwnPassword()]);
    }

    public static function password(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                Accounts::changeOwn($db, Web::actor(), Web::user(), Request::form('current'), Request::form('password'),
                    Request::form('password_repeat'));
                Web::logIn($db, Web::EMPLOYEE, self::id());
                Shared::flash('Your password was changed.');
                return Web::redirect('/my');
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return Web::page('my/password', 'Change password', ['isFirst' => !self::hasOwnPassword(),
            'canWait' => Web::firstStep() === null]);
    }
}
