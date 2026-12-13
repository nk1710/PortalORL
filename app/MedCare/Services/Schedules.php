<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\BadValue;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Validation;
use MedCare\ValidationError;

/** Configurable rules for scheduled drugs. */
final class Schedules
{
    public static function all(Db $db): array
    {
        return $db->all('SELECT * FROM schedule_rules ORDER BY schedule_type');
    }

    public static function names(Db $db): array
    {
        return array_column(self::all($db), 'schedule_type');
    }

    /** Turns "Schedule H1" or "h1" into the configured name. Empty means none. */
    public static function normalise(Db $db, mixed $value): ?string
    {
        $text = (string) preg_replace('/^(schedule|sch\.?)\s*/iu', '', Validation::trim(Validation::string($value)));
        if (in_array(strtoupper($text), ['', 'NONE', 'OTC', '-', 'NA', 'N/A'], true)) {
            return null;
        }
        foreach (self::names($db) as $name) {
            if (strcasecmp($name, $text) === 0) {
                return $name;
            }
        }
        throw new BadValue("'$text' is not known. Add it in Admin settings first");
    }

    public static function add(Db $db, Actor $actor, string $name, bool $requiresPrescription): void
    {
        $name = strtoupper(trim($name));
        if (!preg_match('/^[A-Z0-9]{1,10}$/D', $name)) {
            throw new ValidationError('Schedule type must have 1 to 10 letters or digits.');
        }
        $db->transaction(static function () use ($db, $actor, $name, $requiresPrescription): void {
            if (in_array($name, self::names($db), true)) {
                throw new ValidationError("Schedule type '$name' already exists.");
            }
            $new = ['requires_prescription' => $requiresPrescription];
            $db->run('INSERT INTO schedule_rules VALUES (?, ?)', [$name, (int) $requiresPrescription]);
            Audit::record($db, $actor, 'CREATE', 'schedule_rule', $name, new: $new);
        });
    }

    public static function setRule(Db $db, Actor $actor, string $name, bool $requiresPrescription): void
    {
        $db->transaction(static function () use ($db, $actor, $name, $requiresPrescription): void {
            $row = $db->row('SELECT * FROM schedule_rules WHERE schedule_type = ?', [$name]);
            if (!$row) {
                throw new NotFoundError('Schedule type not found.');
            }
            $db->run('UPDATE schedule_rules SET requires_prescription = ? WHERE schedule_type = ?',
                [(int) $requiresPrescription, $name]);
            Audit::record($db, $actor, 'UPDATE', 'schedule_rule', $name,
                ['requires_prescription' => (bool) $row['requires_prescription']],
                ['requires_prescription' => $requiresPrescription]);
        });
    }
}
