<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Db;
use MedCare\Services\Audit;

/** Rules for attendance, leave and salary. An admin can change every value. */
final class Settings
{
    public const DEFAULTS = [
        'company_name' => 'ORL International Hospital',
        'employee_prefix' => 'ORL',
        // Attendance: minutes, and the share of the shift that has to be worked when the time counts
        'week_off' => 2, // of new employees, see Employees::WEEK_OFF
        'count_days' => 'PUNCH', // see Days::COUNTED_BY
        'grace_minutes' => 15,
        // Attendance on the phone: closer than the radius in metres is the office
        'office_name' => 'ORL International Hospital, Jasola',
        'office_latitude' => '28.5407197',
        'office_longitude' => '77.295892',
        'office_radius' => 100,
        'full_day_percent' => 75,
        'half_day_percent' => 50,
        'lates_per_half_day' => 0,
        // Leave: 1 day = 2 halves
        'leave_per_month' => 3,
        'leave_wait_months' => 6,
        'leave_backdated' => 0,
        'leave_year_start' => 1,
        'leave_carry' => 0,
        // Absences use up the leave that is left, from this month on
        'leave_adjusts' => 1,
        'leave_adjusts_from' => '2026-12',
        // Salary: money in paise, rates in hundredths of a percent
        'salary_days' => 'CALENDAR',
        'off_work_percent' => 0,
        'basic_rate' => 5000,
        'hra_rate' => 5000,
        'pf_esi_from' => '2026-12', // first month with PF and ESIC
        'pf_rate' => 1200,
        'pf_ceiling' => 2_500_000,
        'esi_limit' => 2_100_000,
        'esi_employee_rate' => 75,
        'esi_employer_rate' => 325,
    ];

    /** @return array<string, int|string> */
    public static function all(Db $db): array
    {
        $values = self::DEFAULTS;
        foreach ($db->all('SELECT key, value FROM settings') as $row) {
            if (isset($values[$row['key']])) {
                $values[$row['key']] = is_int($values[$row['key']]) ? (int) $row['value'] : $row['value'];
            }
        }
        return $values;
    }

    public static function save(Db $db, Actor $actor, array $values): void
    {
        $values = array_intersect_key($values, self::DEFAULTS);
        $db->transaction(static function () use ($db, $actor, $values): void {
            $old = array_intersect_key(self::all($db), $values);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool
                => (string) $old[$key] !== (string) $value, ARRAY_FILTER_USE_BOTH);
            if (!$changed) {
                return;
            }
            foreach ($changed as $key => $value) {
                $db->run('INSERT INTO settings (key, value) VALUES (?, ?) '
                    . 'ON CONFLICT (key) DO UPDATE SET value = excluded.value', [$key, (string) $value]);
            }
            Audit::record($db, $actor, 'UPDATE', 'settings', null, array_intersect_key($old, $changed), $changed);
        });
    }
}
