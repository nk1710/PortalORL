<?php
declare(strict_types=1);

namespace Attendance;

use Attendance\Services\Teams;
use MedCare\Actor;
use MedCare\AppError;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Web as Shared;
use Portal\Paths;
use Portal\Request;
use Portal\Response;

/**
 * Session and pages of the attendance module.
 *
 * Its sessions have their own folder, so a login here is never valid in the pharmacy or
 * the other way round. Form protection and messages are shared with MedCare.
 */
final class Web
{
    public const ADMIN = 'admin';
    public const EMPLOYEE = 'employee';
    /** An employee with a team, for the pages below /team */
    public const SUPERVISOR = 'supervisor';
    private const IDLE_SECONDS = [self::ADMIN => 2 * 3600, self::EMPLOYEE => 3600];

    private static ?array $user = null;
    private static string $kind = '';
    /** @var list<int> ids of the employees below the logged-in one */
    private static array $team = [];
    /** @var array{requests: int, punches: int} */
    private static array $waiting = ['requests' => 0, 'punches' => 0];

    public static function startSession(): void
    {
        session_name('attendance_session');
        session_save_path(Paths::folder('attendance/sessions'));
        session_set_cookie_params(['lifetime' => 0, 'path' => '/attendance', 'secure' => Request::isHttps(),
            'httponly' => true, 'samesite' => 'Strict']);
        session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'use_trans_sid' => 0, 'cache_limiter' => '',
            'gc_maxlifetime' => max(self::IDLE_SECONDS), 'gc_probability' => 1, 'gc_divisor' => 100]);
        $limit = self::IDLE_SECONDS[$_SESSION['kind'] ?? ''] ?? max(self::IDLE_SECONDS);
        if (($_SESSION['seen'] ?? time()) < time() - $limit) {
            self::logOut();
        }
        $_SESSION['seen'] = time();
    }

    public static function loadUser(Db $db): void
    {
        self::forget();
        $kind = $_SESSION['kind'] ?? '';
        if (!isset(self::IDLE_SECONDS[$kind])) {
            return;
        }
        $user = self::find($db, $kind, (int) $_SESSION['user_id']);
        if ($user && hash_equals($_SESSION['credential'], self::credential($user))) {
            self::$user = $user;
            self::$kind = $kind;
            self::$team = $kind === self::EMPLOYEE ? Teams::members($db, $user['id']) : [];
            self::$waiting = self::decides() ? Teams::waiting($db, self::team()) : self::$waiting;
        }
    }

    private static function forget(): void
    {
        self::$user = null;
        self::$kind = '';
        self::$team = [];
        self::$waiting = ['requests' => 0, 'punches' => 0];
    }

    private static function find(Db $db, string $kind, int $id): ?array
    {
        return $kind === self::ADMIN ? $db->row('SELECT * FROM admins WHERE id = ? AND active = 1', [$id])
            : $db->row('SELECT * FROM employees WHERE id = ? AND login_active = 1 AND (left_on IS NULL OR left_on >= ?)',
                [$id, Clock::today()]);
    }

    /** Changes with the password, so a reset logs out every device. */
    private static function credential(array $user): string
    {
        return hash('sha256', (string) $user['password_hash']);
    }

    public static function logIn(Db $db, string $kind, int $id): void
    {
        self::logOut();
        $user = self::find($db, $kind, $id);
        $_SESSION += ['kind' => $kind, 'user_id' => $id, 'credential' => self::credential($user)];
        self::loadUser($db);
    }

    public static function logOut(): void
    {
        $_SESSION = ['seen' => time()];
        session_regenerate_id(true);
        self::forget();
    }

    public static function user(): ?array
    {
        return self::$user;
    }

    public static function isAdmin(): bool
    {
        return self::$kind === self::ADMIN;
    }

    public static function isEmployee(): bool
    {
        return self::$kind === self::EMPLOYEE;
    }

    /** An employee who decides about others. */
    public static function isSupervisor(): bool
    {
        return self::$team !== [];
    }

    private static function decides(): bool
    {
        return self::isAdmin() || self::isSupervisor();
    }

    /** The employees about whom the user decides. Null is everybody. @return list<int>|null */
    public static function team(): ?array
    {
        return self::isAdmin() ? null : self::$team;
    }

    /** Every page for admins and supervisors calls this before it shows or changes the data of one employee. */
    public static function requireTeam(int $employeeId): void
    {
        if (!self::isAdmin() && !in_array($employeeId, self::$team, true)) {
            throw new NotFoundError('This employee is not in your team.');
        }
    }

    /** Start of the addresses of the pages that admins and supervisors share. */
    public static function area(): string
    {
        return self::isAdmin() ? '/admin' : '/team';
    }

    /** What waits for a decision of the user. @return array{requests: int, punches: int} */
    public static function waiting(): array
    {
        return self::$waiting;
    }

    /** The page that an employee has to fill in before all others, or null. */
    public static function firstStep(): ?string
    {
        return match (true) {
            !self::isEmployee() => null,
            self::$user['phone'] === '' => '/my/start',
            // Everybody can guess a first name, and a supervisor decides about the salary of others.
            self::isSupervisor() && self::$user['must_change_password'] => '/my/password',
            default => null,
        };
    }

    /** Who is written into the audit log: the user name of an admin, the ID of an employee, or the name of a supervisor. */
    public static function actor(): Actor
    {
        return new Actor(self::$user['id'], match (true) {
            self::isAdmin() => self::$user['username'],
            str_starts_with(App::currentPath(), '/team') => self::$user['name'] . ' (' . self::$user['code'] . ')',
            default => self::$user['code'],
        });
    }

    public static function page(string $view, string $title, array $data = [], int $status = 200): Response
    {
        $content = view("attendance/$view", $data);
        return new Response(view('attendance/layout', ['title' => $title, 'content' => $content]), $status);
    }

    public static function redirect(string $path, array $query = []): Response
    {
        return Response::redirect(hr_url($path, $query));
    }

    /** Runs a form action, shows the result and goes to the given page. The action may return its own message. */
    public static function run(callable $action, string $message, string $path, array $query = []): Response
    {
        try {
            $result = $action();
            Shared::flash(is_string($result) ? $result : $message);
        } catch (AppError $error) {
            Shared::flashErrors($error);
        }
        return self::redirect($path, $query);
    }
}
