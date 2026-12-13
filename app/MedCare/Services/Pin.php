<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\PinError;
use MedCare\ValidationError;

/** Admin PIN: hashing, verification and lockout. */
final class Pin
{
    private const MAX_ATTEMPTS = 3;
    private const LOCK_MINUTES = 5;

    private static function hash(string $value): string
    {
        if (!preg_match('/^[0-9]{4,8}$/D', $value)) {
            throw new ValidationError('The admin PIN must have 4 to 8 digits.');
        }
        return Users::bcrypt($value);
    }

    public static function setInitial(Db $db, string $value): void
    {
        $db->insert('admin_pin', ['id' => 1, 'pin_hash' => self::hash($value), 'updated_at' => Clock::timestamp()]);
    }

    /**
     * Throws PinError unless the PIN is right.
     *
     * This must run before the protected transaction starts. Otherwise a rollback
     * would also undo the counter of failed attempts.
     */
    public static function verify(Db $db, string $value): void
    {
        if ($db->isInTransaction()) {
            throw new \LogicException('verify() must not be called inside a transaction');
        }
        if ($value === '') {
            throw new PinError('Please enter the admin PIN.');
        }
        $target = CentralAdmin::isSetupDone() ? CentralAdmin::db() : $db;
        $problem = $target->transaction(static function () use ($target, $value): string {
            $row = $target->row('SELECT * FROM admin_pin WHERE id = 1');
            $now = Clock::timestamp();
            $attempts = $row['failed_attempts'];
            if ($row['locked_until']) {
                if ($now < $row['locked_until']) {
                    $seconds = strtotime($row['locked_until']) - strtotime($now);
                    return 'The admin PIN is locked. Try again in ' . intdiv($seconds + 59, 60) . ' minute(s).';
                }
                $attempts = 0;
            }
            $lockedUntil = null;
            $problem = '';
            if (password_verify($value, $row['pin_hash'])) {
                $attempts = 0;
            } elseif (++$attempts >= self::MAX_ATTEMPTS) {
                $lockedUntil = date('Y-m-d H:i:s', strtotime($now) + self::LOCK_MINUTES * 60);
                $problem = 'Wrong admin PIN. The PIN is now locked for ' . self::LOCK_MINUTES . ' minutes.';
            } else {
                $problem = 'Wrong admin PIN. ' . (self::MAX_ATTEMPTS - $attempts) . ' attempt(s) left.';
            }
            $target->update('admin_pin', 1, ['failed_attempts' => $attempts, 'locked_until' => $lockedUntil]);
            return $problem;
        });
        if ($problem !== '') {
            throw new PinError($problem);
        }
    }

    public static function change(Db $db, Actor $actor, string $current, string $new): void
    {
        $hash = self::hash($new);
        self::verify($db, $current);
        $db->transaction(static function () use ($db, $actor, $hash): void {
            $db->update('admin_pin', 1, ['pin_hash' => $hash, 'updated_at' => Clock::timestamp()]);
            Audit::record($db, $actor, 'CHANGE_PIN', 'admin_pin');
        });
        if (CentralAdmin::isSetupDone()) {
            CentralAdmin::updatePin($hash);
        }
    }
}
