<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\Services\CentralAdmin;
use MedCare\Services\Pin;
use MedCare\Validation;
use MedCare\ValidationError;

/** Admins and employee logins. */
final class Accounts
{
    private const MIN_PASSWORD_LENGTH = 8;
    private const MAX_PASSWORD_BYTES = 72; // bcrypt ignores anything longer
    /** Checked when the user name is unknown, so both cases take the same time. */
    private const DUMMY_HASH = '$2y$12$41f1F8B4MSqBaq01yh5c1eqC9hmC/OBkha33PEdu1RQbDj1UWniq.';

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

    /**
     * The user name is the employee ID, the mobile number, the name or the first name.
     * When it and the password fit more than one person, nobody is logged in; the mobile number or the ID then helps.
     *
     * @return int|null id of the employee
     */
    public static function checkEmployee(Db $db, string $username, string $password): ?int
    {
        $rows = $db->all('SELECT id, code, name, phone, password_hash FROM employees WHERE login_active = 1 AND password_hash IS NOT NULL');
        $username = trim($username);
        try {
            $phone = Validation::phone($username);
        } catch (BadValue) {
            $phone = null;
        }
        $name = Employees::nameKey($username);
        $tests = [
            static fn (array $row): bool => strcasecmp($row['code'], $username) === 0,
            static fn (array $row): bool => $phone !== null && $row['phone'] === $phone,
            static fn (array $row): bool => $name !== '' && Employees::nameKey($row['name']) === $name,
            static fn (array $row): bool => $name !== '' && Employees::firstName($row['name']) === $name,
        ];
        foreach ($tests as $test) {
            $found = array_filter($rows, $test);
            if ($found) {
                $fitting = array_values(array_filter($found,
                    static fn (array $row): bool => self::matches($password, $row['password_hash'])));
                return count($fitting) === 1 ? $fitting[0]['id'] : null;
            }
        }
        self::matches($password, null);
        return null;
    }

    /** Sets the first name as password, which the employee has to change at the first login, and returns it. */
    public static function resetEmployee(Db $db, Actor $actor, array $employee): string
    {
        $password = Employees::firstName($employee['name']);
        // It is no secret, so the faster hash is enough; this keeps the list of all new logins quick.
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
