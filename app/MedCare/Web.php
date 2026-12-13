<?php
declare(strict_types=1);

namespace MedCare;

use MedCare\Services\Users;
use Portal\Paths;
use Portal\Request;
use Portal\Response;

/** Session, login state, form protection and messages of the current request. */
final class Web
{
    private const COOKIE = 'medcare_session';
    private const IDLE_SECONDS = 12 * 3600;
    private const MAX_LINES = 200;

    private static ?array $user = null;

    public static function startSession(): void
    {
        session_name(self::COOKIE);
        session_save_path(Paths::folder('sessions'));
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/medcare', 'secure' => Request::isHttps(),
            'httponly' => true, 'samesite' => 'Strict',
        ]);
        session_start([
            'use_strict_mode' => 1, 'use_only_cookies' => 1, 'use_trans_sid' => 0, 'cache_limiter' => '',
            'gc_maxlifetime' => self::IDLE_SECONDS, 'gc_probability' => 1, 'gc_divisor' => 100,
        ]);
        if (($_SESSION['seen'] ?? time()) < time() - self::IDLE_SECONDS) {
            self::logOut();
        }
        $_SESSION['seen'] = time();
    }

    // --- Login -----------------------------------------------------------------

    /** Finds the user of this session. A new password or a blocked account ends it. */
    public static function loadUser(Db $db): void
    {
        self::$user = isset($_SESSION['user_id']) ? Users::findActive($db, $_SESSION['user_id']) : null;
        if (self::$user && !hash_equals($_SESSION['credential'] ?? '', self::credential(self::$user))) {
            self::$user = null;
        }
    }

    /** Changes with the password, so a reset logs out every device of the user. */
    private static function credential(array $user): string
    {
        return hash('sha256', $user['password_hash']);
    }

    public static function logIn(array $user): void
    {
        self::logOut();
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['credential'] = self::credential($user);
        self::$user = $user;
    }

    /** Clears the session and gives the browser a new session id. */
    public static function logOut(): void
    {
        $_SESSION = ['seen' => time()];
        session_regenerate_id(true);
        self::$user = null;
    }

    public static function user(): ?array
    {
        return self::$user;
    }

    public static function isAdmin(): bool
    {
        return (self::$user['role'] ?? '') === 'ADMIN';
    }

    public static function actor(): Actor
    {
        return new Actor(self::$user['id'], self::$user['username']);
    }

    /** After an admin resets their own password, this browser stays logged in. */
    public static function refreshCredential(Db $db): void
    {
        $user = Users::findActive($db, self::$user['id']);
        if ($user) {
            $_SESSION['credential'] = self::credential($user);
        }
    }

    // --- Protection against forged forms ---------------------------------------

    public static function csrfToken(): string
    {
        return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    }

    public static function hasValidCsrfToken(): bool
    {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? Request::form('csrf_token');
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $sent);
    }

    // --- Messages and pages ------------------------------------------------------

    /** Shows a message on the next page. $kind is success, info, warning or danger. */
    public static function flash(string $message, string $kind = 'success'): void
    {
        $_SESSION['messages'][] = [$kind, $message];
    }

    public static function flashErrors(AppError $error): void
    {
        foreach ($error->errors as $message) {
            self::flash($message, 'danger');
        }
    }

    public static function takeMessages(): array
    {
        $messages = $_SESSION['messages'] ?? [];
        unset($_SESSION['messages']);
        return $messages;
    }

    /** Renders a view of app/views/medcare inside the layout. */
    public static function page(Db $db, string $view, string $title, array $data = [], int $status = 200): Response
    {
        $store = Services\Settings::all($db);
        $content = view("medcare/$view", $data + ['store' => $store, 'today' => Clock::today()]);
        return new Response(view('medcare/layout',
            ['title' => $title, 'content' => $content, 'store' => $store]), $status);
    }

    public static function redirect(string $path, array $query = []): Response
    {
        return Response::redirect(url($path, $query));
    }

    /** Runs a form action, shows the result and goes to the given page. */
    public static function run(callable $action, string $message, string $path): Response
    {
        try {
            $action();
            self::flash($message);
        } catch (AppError $error) {
            self::flashErrors($error);
        }
        return self::redirect($path);
    }

    /** Text of the search box of a list. */
    public static function searchText(): string
    {
        return mb_substr(Validation::trim(Request::query('q')), 0, 100);
    }

    // --- JSON requests -------------------------------------------------------------

    public static function json(): array
    {
        return Request::json() ?? throw new ValidationError('The request is not valid.');
    }

    /** The list of lines of a JSON request after checking its shape. */
    public static function jsonLines(array $data): array
    {
        $lines = $data['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines)
                || count(array_filter($lines, is_array(...))) !== count($lines)) {
            throw new ValidationError('The list of medicines is not valid.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new ValidationError('At most ' . self::MAX_LINES . ' lines are possible.');
        }
        return $lines;
    }
}
