<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\ValidationError;

/** User accounts, login and first-run setup. */
final class Users
{
    public const ROLES = ['STAFF', 'ADMIN'];
    private const MIN_PASSWORD_LENGTH = 8;
    private const MAX_PASSWORD_BYTES = 72; // bcrypt ignores anything longer
    /** Checked when the user name is unknown, so both cases take the same time. */
    private const DUMMY_HASH = '$2y$12$41f1F8B4MSqBaq01yh5c1eqC9hmC/OBkha33PEdu1RQbDj1UWniq.';

    public static function bcrypt(string $value): string
    {
        return password_hash($value, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    private static function hash(string $password): string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new ValidationError('Password must have at least ' . self::MIN_PASSWORD_LENGTH . ' characters.');
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES || str_contains($password, "\0")) {
            throw new ValidationError('Password is too long.');
        }
        return self::bcrypt($password);
    }

    public static function isSetupDone(Db $db): bool
    {
        return $db->row('SELECT 1 FROM admin_pin') !== null;
    }

    /** Creates the first admin account and the admin PIN together. */
    public static function firstRunSetup(Db $db, string $storeName, string $username, string $password,
                                         string $pin): void
    {
        if (trim($storeName) === '') {
            throw new ValidationError('Store name is required.');
        }
        $db->transaction(static function () use ($db, $storeName, $username, $password, $pin): void {
            if (self::isSetupDone($db)) {
                throw new ValidationError('Setup has already been completed.');
            }
            $id = self::insert($db, $username, $password, 'ADMIN');
            Pin::setInitial($db, $pin);
            Settings::save($db, 'store_name', trim($storeName));
            Audit::record($db, new Actor($id, trim($username)), 'FIRST_RUN_SETUP', 'user', $id);
        });
    }

    private static function insert(Db $db, string $username, string $password, string $role): int
    {
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/D', $username)) {
            throw new ValidationError('Username must have 3 to 32 letters, digits, dots, dashes or underscores.');
        }
        if (!in_array($role, self::ROLES, true)) {
            throw new ValidationError('Role is not valid.');
        }
        if ($db->row('SELECT 1 FROM users WHERE username = ?', [$username])) {
            throw new ValidationError("The username '$username' is already in use.");
        }
        return $db->insert('users', ['username' => $username, 'password_hash' => self::hash($password),
            'role' => $role, 'created_at' => Clock::timestamp()]);
    }

    /** Returns the active user when the user name and password are right. */
    public static function authenticate(Db $db, string $username, string $password): ?array
    {
        $user = $db->row('SELECT * FROM users WHERE username = ? AND active = 1', [trim($username)]);
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            return null;
        }
        $matches = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);
        return $user && $matches ? $user : null;
    }

    public static function findActive(Db $db, int $id): ?array
    {
        return $db->row('SELECT * FROM users WHERE id = ? AND active = 1', [$id]);
    }

    public static function all(Db $db): array
    {
        return $db->all('SELECT * FROM users ORDER BY username');
    }

    public static function create(Db $db, Actor $actor, string $username, string $password, string $role): void
    {
        $db->transaction(static function () use ($db, $actor, $username, $password, $role): void {
            $id = self::insert($db, $username, $password, $role);
            Audit::record($db, $actor, 'CREATE', 'user', $id, new: ['username' => trim($username), 'role' => $role]);
        });
    }

    /** Changes role and status, and optionally resets the password. */
    public static function update(Db $db, Actor $actor, int $id, string $role, bool $active,
                                  string $newPassword = ''): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new ValidationError('Role is not valid.');
        }
        $db->transaction(static function () use ($db, $actor, $id, $role, $active, $newPassword): void {
            $user = $db->row('SELECT * FROM users WHERE id = ?', [$id]);
            if (!$user) {
                throw new NotFoundError('User not found.');
            }
            $losesAdmin = $user['role'] === 'ADMIN' && $user['active'] && ($role !== 'ADMIN' || !$active);
            if ($losesAdmin && !$db->row(
                "SELECT 1 FROM users WHERE role = 'ADMIN' AND active = 1 AND id <> ?", [$id])) {
                throw new ValidationError('There must be at least one active admin.');
            }
            $db->update('users', $id, ['role' => $role, 'active' => (int) $active]);
            $new = ['role' => $role, 'active' => $active];
            if ($newPassword !== '') {
                $db->update('users', $id, ['password_hash' => self::hash($newPassword)]);
                $new['password'] = 'reset';
            }
            Audit::record($db, $actor, 'UPDATE', 'user', $id,
                ['role' => $user['role'], 'active' => (bool) $user['active']], $new);
        });
    }
}
