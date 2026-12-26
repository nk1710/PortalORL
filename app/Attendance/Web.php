<?php
declare(strict_types=1);

namespace Attendance;

use MedCare\Actor;
use MedCare\AppError;
use MedCare\BadValue;
use MedCare\Db;
use MedCare\Validation;
use MedCare\ValidationError;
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
    /** Tables with the accounts of each portal */
    private const TABLES = [self::ADMIN => 'admins', self::EMPLOYEE => 'employees'];
    private const IDLE_SECONDS = [self::ADMIN => 2 * 3600, self::EMPLOYEE => 3600];

    private static ?array $user = null;
    private static string $kind = '';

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
        self::$user = null;
        self::$kind = '';
        $kind = $_SESSION['kind'] ?? '';
        if (!isset(self::TABLES[$kind])) {
            return;
        }
        $user = self::find($db, $kind, (int) $_SESSION['user_id']);
        if ($user && hash_equals($_SESSION['credential'], self::credential($user))) {
            self::$user = $user;
            self::$kind = $kind;
        }
    }

    private static function find(Db $db, string $kind, int $id): ?array
    {
        $active = $kind === self::ADMIN ? 'active' : 'login_active';
        return $db->row('SELECT * FROM ' . self::TABLES[$kind] . " WHERE id = ? AND $active = 1", [$id]);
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
        self::$user = null;
        self::$kind = '';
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

    /** Who is written into the audit log: the user name of an admin or the ID of an employee. */
    public static function actor(): Actor
    {
        return new Actor(self::$user['id'], self::$user[self::isAdmin() ? 'username' : 'code']);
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

    /**
     * Reads a column of a table in a form, such as "off[12]". The form must end with the field "complete", because PHP
     * cuts off forms with very many fields without a word.
     *
     * @param array<int, string> $names employee id => name; other ids are ignored
     * @param callable $parser throws BadValue
     * @return array<int, int|null> employee id => number, or null for an empty field
     */
    public static function numbers(string $field, array $names, string $label, callable $parser): array
    {
        if (!Request::has('complete')) {
            throw new ValidationError('The table is too long to be saved at once. Please choose a branch or a department first.');
        }
        $values = $errors = [];
        foreach (is_array($_POST[$field] ?? null) ? $_POST[$field] : [] as $id => $value) {
            if (!isset($names[$id]) || !is_string($value)) {
                continue;
            }
            try {
                $value = str_replace(',', '.', Validation::trim($value));
                $values[$id] = $value === '' ? null : $parser($value);
            } catch (BadValue $error) {
                $errors[] = "{$names[$id]}: $label {$error->getMessage()}.";
            }
        }
        return $errors ? throw new ValidationError($errors) : $values;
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
