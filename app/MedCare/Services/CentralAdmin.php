<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\ValidationError;
use Portal\Paths;

/**
 * Shared administrator accounts and admin PIN across all pharmacy branches.
 *
 * Staff accounts and store data live in each branch's own database, while
 * admins and the admin PIN are shared so one admin can open any branch.
 */
final class CentralAdmin
{
    public static function db(): Db
    {
        $db = new Db(Paths::folder('medcare') . '/central.db');
        $db->run('CREATE TABLE IF NOT EXISTS admins ('
            . 'username TEXT PRIMARY KEY COLLATE NOCASE, '
            . 'password_hash TEXT NOT NULL, '
            . 'active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)), '
            . 'is_admin INTEGER NOT NULL DEFAULT 1 CHECK (is_admin IN (0, 1)), '
            . 'created_at TEXT NOT NULL)');
        $db->run('CREATE TABLE IF NOT EXISTS admin_pin ('
            . 'id INTEGER PRIMARY KEY CHECK (id = 1), '
            . 'pin_hash TEXT NOT NULL, '
            . 'failed_attempts INTEGER NOT NULL DEFAULT 0, '
            . 'locked_until TEXT, '
            . 'updated_at TEXT NOT NULL)');
        return $db;
    }

    public static function isSetupDone(): bool
    {
        $db = self::db();
        return $db->row('SELECT 1 FROM admin_pin WHERE id = 1') !== null
            && $db->row('SELECT 1 FROM admins WHERE is_admin = 1 AND active = 1') !== null;
    }

    public static function saveInitial(string $username, string $passwordHash, string $pinHash): void
    {
        $now = Clock::timestamp();
        $db = self::db();
        $db->transaction(static function () use ($db, $username, $passwordHash, $pinHash, $now): void {
            $db->run('INSERT OR REPLACE INTO admins (username, password_hash, active, is_admin, created_at) '
                . 'VALUES (?, ?, 1, 1, ?)', [trim($username), $passwordHash, $now]);
            $db->run('INSERT OR REPLACE INTO admin_pin (id, pin_hash, failed_attempts, locked_until, updated_at) '
                . 'VALUES (1, ?, 0, NULL, ?)', [$pinHash, $now]);
        });
    }

    /** Copies existing admin accounts and PIN into central storage if needed. */
    public static function seedFromBranch(Db $branchDb): void
    {
        if (self::isSetupDone() || !Users::isSetupDone($branchDb)) {
            return;
        }
        $pin = $branchDb->row('SELECT * FROM admin_pin WHERE id = 1');
        $admins = $branchDb->all("SELECT * FROM users WHERE role = 'ADMIN'");
        if (!$pin || !$admins) {
            return;
        }
        $db = self::db();
        $db->transaction(static function () use ($db, $pin, $admins): void {
            if ($db->row('SELECT 1 FROM admin_pin WHERE id = 1')) {
                return;
            }
            $db->run('INSERT INTO admin_pin (id, pin_hash, failed_attempts, locked_until, updated_at) '
                . 'VALUES (1, ?, ?, ?, ?)',
                [$pin['pin_hash'], (int) $pin['failed_attempts'], $pin['locked_until'], $pin['updated_at']]);
            foreach ($admins as $admin) {
                $db->run('INSERT OR REPLACE INTO admins (username, password_hash, active, is_admin, created_at) '
                    . 'VALUES (?, ?, ?, 1, ?)',
                    [$admin['username'], $admin['password_hash'], (int) $admin['active'], $admin['created_at']]);
            }
        });
    }

    /** Ensures all shared admins, the shared PIN, and default store name exist in the branch database. */
    public static function syncToBranch(Db $branchDb, string $branchSlug): void
    {
        self::seedFromBranch($branchDb);
        if (!self::isSetupDone()) {
            return;
        }
        $central = self::db();
        $admins = $central->all('SELECT * FROM admins');
        $pin = $central->row('SELECT * FROM admin_pin WHERE id = 1');
        $branchDb->transaction(static function () use ($branchDb, $admins, $pin, $branchSlug): void {
            foreach ($admins as $admin) {
                $existing = $branchDb->row('SELECT id, role FROM users WHERE username = ?', [$admin['username']]);
                if ((int) $admin['is_admin'] === 1) {
                    if ($existing) {
                        $branchDb->update('users', (int) $existing['id'], [
                            'password_hash' => $admin['password_hash'],
                            'role' => 'ADMIN',
                            'active' => (int) $admin['active'],
                        ]);
                    } else {
                        $branchDb->insert('users', [
                            'username' => $admin['username'],
                            'password_hash' => $admin['password_hash'],
                            'role' => 'ADMIN',
                            'active' => (int) $admin['active'],
                            'created_at' => $admin['created_at'],
                        ]);
                    }
                } elseif ($existing && $existing['role'] === 'ADMIN') {
                    // Demoted in another branch: remove admin rights here too.
                    $branchDb->update('users', (int) $existing['id'], ['role' => 'STAFF', 'active' => 0]);
                }
            }
            if ($pin) {
                $branchDb->run('INSERT OR REPLACE INTO admin_pin (id, pin_hash, failed_attempts, locked_until, updated_at) '
                    . 'VALUES (1, ?, ?, ?, ?)',
                    [$pin['pin_hash'], (int) $pin['failed_attempts'], $pin['locked_until'], $pin['updated_at']]);
            }
            if (!$branchDb->row("SELECT 1 FROM settings WHERE key = 'store_name'")) {
                Settings::save($branchDb, 'store_name', Branches::defaultStoreName($branchSlug));
            }
        });
    }

    public static function ensureNotStaffElsewhere(string $username, string $currentBranch): void
    {
        $username = trim($username);
        foreach (Branches::ALL as $slug => $label) {
            if ($slug === $currentBranch) {
                continue;
            }
            $file = Paths::folder("medcare/$slug") . '/medstore.db';
            if (!is_file($file)) {
                continue;
            }
            $other = new Db($file);
            if ($other->row("SELECT 1 FROM users WHERE username = ? AND role <> 'ADMIN'", [$username])) {
                throw new ValidationError("The username '$username' is already used by a staff member in $label.");
            }
        }
    }

    public static function upsertAdmin(string $username, string $passwordHash, bool $active): void
    {
        $username = trim($username);
        $db = self::db();
        $existing = $db->row('SELECT created_at FROM admins WHERE username = ?', [$username]);
        $db->run('INSERT OR REPLACE INTO admins (username, password_hash, active, is_admin, created_at) '
            . 'VALUES (?, ?, ?, 1, ?)',
            [$username, $passwordHash, (int) $active, $existing['created_at'] ?? Clock::timestamp()]);
    }

    public static function demoteAdmin(string $username): void
    {
        self::db()->run('UPDATE admins SET is_admin = 0, active = 0 WHERE username = ?', [trim($username)]);
    }

    public static function hasOtherActiveAdmin(string $username): bool
    {
        return self::db()->row(
            'SELECT 1 FROM admins WHERE is_admin = 1 AND active = 1 AND username <> ?',
            [trim($username)]
        ) !== null;
    }

    public static function updatePin(string $newHash): void
    {
        self::db()->update('admin_pin', 1, ['pin_hash' => $newHash, 'updated_at' => Clock::timestamp()]);
    }
}
