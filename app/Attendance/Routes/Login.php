<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Services\Accounts;
use Attendance\Web;
use MedCare\AppError;
use MedCare\Db;
use MedCare\ValidationError;
use MedCare\Web as Shared;
use Portal\Log;
use Portal\Request;
use Portal\Response;
use Portal\Throttle;

/** First-run setup, and the separate logins of admins and employees. */
final class Login
{
    public static function start(Db $db): Response
    {
        return match (true) {
            Web::isAdmin() => Web::redirect('/admin'),
            Web::isEmployee() => Web::redirect('/my'),
            default => new Response(view('attendance/start')),
        };
    }

    public static function setup(Db $db): Response
    {
        if (Accounts::isSetupDone($db)) {
            return Web::redirect('/admin/login');
        }
        if (Request::method() === 'POST') {
            $owner = Request::form('owner_username');
            $throttle = new Throttle('attendance-setup');
            try {
                if ($minutes = $throttle->minutesLeft($owner)) {
                    throw new ValidationError("Too many wrong tries. Please try again in $minutes minute(s).");
                }
                Accounts::setup($db, ['username' => $owner, 'password' => Request::form('owner_password'),
                    'pin' => Request::form('owner_pin')], Request::form('username'), Request::form('password'),
                    Request::form('password_repeat'));
                Shared::flash('Setup is complete. Please log in with the new admin account.');
                return Web::redirect('/admin/login');
            } catch (AppError $error) {
                $throttle->failed($owner);
                Shared::flashErrors($error);
            }
        }
        return Web::page('setup', 'First-run setup');
    }

    public static function admin(Db $db): Response
    {
        return self::logIn($db, Web::ADMIN, Accounts::checkAdmin(...), '/admin', 'Wrong username or password.');
    }

    public static function employee(Db $db): Response
    {
        return self::logIn($db, Web::EMPLOYEE, Accounts::checkEmployee(...), '/my', 'Wrong name, mobile number or password.');
    }

    private static function logIn(Db $db, string $kind, callable $check, string $home, string $wrong): Response
    {
        if ($kind === Web::ADMIN ? Web::isAdmin() : Web::isEmployee()) {
            return Web::redirect($home);
        }
        if (Request::method() === 'POST') {
            $username = Request::form('username');
            $throttle = new Throttle("attendance-$kind");
            $minutes = $throttle->minutesLeft($username);
            if ($minutes) {
                Shared::flash("Too many wrong logins. Please try again in $minutes minute(s).", 'danger');
            } elseif ($id = $check($db, $username, Request::form('password'))) {
                $throttle->succeeded($username);
                Web::logIn($db, $kind, $id);
                Log::info("Attendance: $kind id $id logged in");
                // The first name as password is only a start, so every login offers to change it.
                return Web::redirect($kind === Web::EMPLOYEE && Web::user()['must_change_password'] ? '/my/password' : $home);
            } else {
                $throttle->failed($username);
                Log::warning("Attendance: failed $kind login from " . Request::ip());
                Shared::flash($wrong, 'danger');
            }
        }
        return Web::page('login', 'Log in', ['isAdmin' => $kind === Web::ADMIN]);
    }

    public static function logOut(Db $db): Response
    {
        $login = Web::isAdmin() ? '/admin/login' : '/login';
        Web::logOut();
        return Web::redirect($login);
    }
}
