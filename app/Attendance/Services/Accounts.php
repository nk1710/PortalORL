<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Services\CentralAdmin;
use MedCare\Services\Pin;
use MedCare\ValidationError;

/** Admins and employee logins. */
final class Accounts
{
    private const MIN_PASSWORD_LENGTH = 8;
    private const MAX_PASSWORD_BYTES = 72; // bcrypt ignores anything longer
    /** Checked when the user name is unknown, so both cases take the same time. */
    private const DUMMY_HASH = '$2y$12$41f1F8B4MSqBaq01yh5c1eqC9hmC/OBkha33PEdu1RQbDj1UWniq.';
    /** Without letters and digits that look alike */
    private const TEMPORARY_LETTERS = 'abcdefghjkmnpqrstuvwxyz23456789';

    private static function hash(string $password, string $repeated): string
    {
        if ($password !== $repeated) {
            throw new ValidationError('The two passwords are not the same.');
        }
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new ValidationError('The password must have at least ' . self::MIN_PASSWORD_LENGTH . ' characters.');
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES || str_contains($password, "\0")) {
            throw new ValidationError('The password is too long.');
        }
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    private static function matches(string $password, ?string $hash): bool
    {
        return strlen($password) <= self::MAX_PASSWORD_BYTES
            && password_verify($password, $hash ?? self::DUMMY_HASH) && $hash !== null;
    }

    public static function isSetupDone(Db $db): bool
    {
        return $db->row('SELECT 1 FROM admins') !== null;
    }

    /**
     * Creates the first admin. A MedCare admin has to confirm it, because the first
     * visitor of the page must not be able to make themselves admin.
     *
     * @param array{username: string, password: string, pin: string} $owner
     */
    public static function setup(Db $db, array $owner, string $username, string $password, string $repeated): void
    {
        if (!CentralAdmin::isSetupDone()) {
            throw new ValidationError('Please finish the setup of MedCare first. Its admin confirms this setup.');
        }
        $central = CentralAdmin::db();
        $admin = $central->row('SELECT * FROM admins WHERE username = ? AND active = 1 AND is_admin = 1',
            [trim($owner['username'])]);
        if (!self::matches($owner['password'], $admin['password_hash'] ?? null)) {
            throw new ValidationError('The username or password of the MedCare admin is wrong.');
        }
        Pin::verify($central, $owner['pin']);
        $hash = self::hash($password, $repeated);
        $db->transaction(static function () use ($db, $username, $hash): void {
            if (self::isSetupDone($db)) {
                throw new ValidationError('The setup has already been completed.');
            }
            $id = self::insert($db, $username, $hash);
            Audit::record($db, new Actor($id, trim($username)), 'FIRST_RUN_SETUP', 'admin', $id);
        });
    }

    private static function insert(Db $db, string $username, string $hash): int
    {
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/D', $username)) {
            throw new ValidationError('The username must have 3 to 32 letters, digits, dots, dashes or underscores.');
        }
        if ($db->row('SELECT 1 FROM admins WHERE username = ?', [$username])) {
            throw new ValidationError("The username '$username' is already in use.");
        }
        return $db->insert('admins', ['username' => $username, 'password_hash' => $hash,
            'created_at' => Clock::timestamp()]);
    }

    public static function createAdmin(Db $db, Actor $actor, string $username, string $password, string $repeated): void
    {
        $hash = self::hash($password, $repeated);
        $db->transaction(static function () use ($db, $actor, $username, $hash): void {
            $id = self::insert($db, $username, $hash);
            Audit::record($db, $actor, 'CREATE', 'admin', $id, new: ['username' => trim($username)]);
        });
    }

    public static function updateAdmin(Db $db, Actor $actor, int $id, bool $active, string $password): void
    {
        $hash = $password === '' ? null : self::hash($password, $password);
        $db->transaction(static function () use ($db, $actor, $id, $active, $hash): void {
            $admin = $db->row('SELECT * FROM admins WHERE id = ?', [$id]) ?? throw new NotFoundError('Admin not found.');
            if (!$active && !$db->row('SELECT 1 FROM admins WHERE active = 1 AND id <> ?', [$id])) {
                throw new ValidationError('There must be at least one active admin.');
            }
            $db->update('admins', $id, ['active' => (int) $active] + ($hash ? ['password_hash' => $hash] : []));
            Audit::record($db, $actor, 'UPDATE', 'admin', $id, ['active' => (bool) $admin['active']],
                ['active' => $active] + ($hash ? ['password' => 'reset'] : []));
        });
    }

    /** @return int|null id of the admin */
    public static function checkAdmin(Db $db, string $username, string $password): ?int
    {
        $admin = $db->row('SELECT * FROM admins WHERE username = ? AND active = 1', [trim($username)]);
        return self::matches($password, $admin['password_hash'] ?? null) ? $admin['id'] : null;
    }

    /** @return int|null id of the employee */
    public static function checkEmployee(Db $db, string $code, string $password): ?int
    {
        $employee = $db->row('SELECT * FROM employees WHERE code = ? AND login_active = 1', [trim($code)]);
        return self::matches($password, $employee['password_hash'] ?? null) ? $employee['id'] : null;
    }

    /** Sets a random password that the employee has to change at the first login, and returns it. */
    public static function resetEmployee(Db $db, Actor $actor, array $employee): string
    {
        $password = '';
        for ($i = 0; $i < 10; $i++) {
            $password .= self::TEMPORARY_LETTERS[random_int(0, strlen(self::TEMPORARY_LETTERS) - 1)];
        }
        // It is random, so the faster hash is safe; this keeps the list of all new logins quick.
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
        $db->transaction(static function () use ($db, $actor, $employee, $hash): void {
            $db->update('employees', $employee['id'], ['password_hash' => $hash, 'must_change_password' => 1]);
            Audit::record($db, $actor, 'RESET_LOGIN', 'employee', $employee['code']);
        });
        return $password;
    }

    public static function changeOwn(Db $db, Actor $actor, array $employee, string $current, string $new,
                                     string $repeated): void
    {
        if (!self::matches($current, $employee['password_hash'])) {
            throw new ValidationError('The current password is wrong.');
        }
        if ($current === $new) {
            throw new ValidationError('Please choose a password that is different from the current one.');
        }
        $hash = self::hash($new, $repeated);
        $db->transaction(static function () use ($db, $actor, $employee, $hash): void {
            $db->update('employees', $employee['id'], ['password_hash' => $hash, 'must_change_password' => 0]);
            Audit::record($db, $actor, 'CHANGE_PASSWORD', 'employee', $employee['code']);
        });
    }
}
