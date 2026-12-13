<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Branches;
use MedCare\Db;
use MedCare\Services\Users;
use MedCare\ValidationError;
use MedCare\Web;
use Portal\Log;
use Portal\Paths;
use Portal\Request;
use Portal\Response;
use Portal\Throttle;

/** First-run setup, login and logout. */
final class Accounts
{
    private const KEY_FILE = 'setup-key.txt';

    public static function setup(Db $db): Response
    {
        if (Users::isSetupDone($db)) {
            return Web::redirect('/login');
        }
        $key = self::setupKey();
        if (Request::method() === 'POST') {
            try {
                if ($key !== '' && !hash_equals($key, trim(Request::form('setup_key')))) {
                    throw new ValidationError('The setup key is not right.');
                }
                if (Request::form('password') !== Request::form('password_repeat')) {
                    throw new ValidationError('The two passwords are not the same.');
                }
                if (Request::form('pin') !== Request::form('pin_repeat')) {
                    throw new ValidationError('The two PINs are not the same.');
                }
                Users::firstRunSetup($db, mb_substr(Request::form('store_name'), 0, 200),
                    Request::form('username'), Request::form('password'), Request::form('pin'));
                @unlink(Paths::folder() . '/' . self::KEY_FILE);
                Web::flash('Setup is complete. Please log in.');
                return Web::redirect('/login');
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'setup', 'First-run setup', [
            'needs_key' => $key !== '',
            'key_file' => basename(Paths::data()) . '/' . self::KEY_FILE,
            'default_store_name' => Branches::defaultStoreName(),
        ]);
    }

    /**
     * A key that only the owner of the hosting can read. Without it, the first
     * visitor of a new website could make themselves admin.
     */
    private static function setupKey(): string
    {
        if (PHP_SAPI === 'cli-server' && getenv('PORTAL_SKIP_SETUP_KEY') === '1') {
            return ''; // only for trying the portal on your own computer
        }
        $file = Paths::folder() . '/' . self::KEY_FILE;
        $key = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if (strlen($key) < 32) {
            $key = bin2hex(random_bytes(16));
            file_put_contents($file, "$key\n", LOCK_EX);
        }
        return $key;
    }

    public static function logIn(Db $db): Response
    {
        if (Web::user()) {
            return Web::redirect('/');
        }
        if (Request::method() === 'POST') {
            $username = Request::form('username');
            $throttle = new Throttle('medcare');
            $minutes = $throttle->minutesLeft($username);
            if ($minutes) {
                Web::flash("Too many wrong logins. Please try again in $minutes minute(s).", 'danger');
            } elseif ($user = Users::authenticate($db, $username, Request::form('password'))) {
                $throttle->succeeded($username);
                Web::logIn($user);
                Log::info("User id {$user['id']} logged in");
                return Web::redirect('/');
            } else {
                $throttle->failed($username);
                Log::warning('Failed login from ' . Request::ip());
                Web::flash('Wrong username or password.', 'danger');
            }
        }
        return Web::page($db, 'login', 'Log in');
    }

    public static function logOut(Db $db): Response
    {
        Web::logOut();
        return Web::redirect('/login');
    }
}
