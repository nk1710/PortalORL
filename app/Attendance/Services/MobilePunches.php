<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/**
 * Attendance that employees mark on the phone.
 *
 * The time is that of the server. The place comes from the phone, so it can be forged by somebody who tries hard;
 * an admin can therefore reject every punch. Only approved punches count for the attendance and the salary.
 */
final class MobilePunches
{
    public const KINDS = ['IN' => 'In', 'OUT' => 'Out'];
    public const PLACES = ['OFFICE' => 'Office', 'REMOTE' => 'Remote'];
    /** A location that is less exact than this cannot show that somebody is at the office. */
    public const MAX_ACCURACY = 200;
    /** The attendance counts punches closer together as one. */
    private const MINUTES_BETWEEN = 5;
    private const EARTH_RADIUS = 6_371_000;

    /** Metres between two places. */
    public static function distance(float $latitude, float $longitude, float $otherLatitude, float $otherLongitude): int
    {
        [$a, $b] = [deg2rad($latitude), deg2rad($otherLatitude)];
        $half = sin(($b - $a) / 2) ** 2 + cos($a) * cos($b) * sin(deg2rad($otherLongitude - $longitude) / 2) ** 2;
        return (int) round(2 * self::EARTH_RADIUS * asin(min(1.0, sqrt($half))));
    }

    /** Saves a punch at the time of the server and returns it. */
    public static function mark(Db $db, Actor $actor, int $employeeId, string $kind, float $latitude, float $longitude,
                                float $accuracy): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new ValidationError('Please press "In" or "Out".');
        }
        if (!is_finite($latitude) || !is_finite($longitude) || !is_finite($accuracy) || abs($latitude) > 90
                || abs($longitude) > 180 || $accuracy < 0) {
            throw new ValidationError('Your location could not be read. Please try again.');
        }
        return $db->transaction(static function () use ($db, $actor, $employeeId, $kind, $latitude, $longitude, $accuracy): array {
            $employee = Employees::get($db, $employeeId);
            $now = date('Y-m-d H:i');
            $day = Clock::today();
            if ($day < $employee['joined_on'] || ($employee['left_on'] !== null && $day > $employee['left_on'])) {
                throw new ValidationError('Today is outside your employment. Please ask the admin.');
            }
            Payroll::requireOpen($db, $day, $day);
            $last = $db->row("SELECT * FROM mobile_punches WHERE employee_id = ? AND status <> 'REJECTED' AND at > ? "
                . 'ORDER BY id DESC LIMIT 1', [$employeeId, date('Y-m-d H:i', time() - self::MINUTES_BETWEEN * 60)]);
            if ($last !== null) {
                throw new ValidationError('Your attendance was saved at ' . substr($last['at'], 11) . ' already. '
                    . 'You can mark it again after ' . self::MINUTES_BETWEEN . ' minutes.');
            }
            $settings = Settings::all($db);
            $distance = self::distance($latitude, $longitude, (float) $settings['office_latitude'], (float) $settings['office_longitude']);
            $isOffice = $distance <= $settings['office_radius'] && $accuracy <= self::MAX_ACCURACY;
            $punch = ['employee_id' => $employeeId, 'at' => $now, 'kind' => $kind, 'place' => $isOffice ? 'OFFICE' : 'REMOTE',
                'latitude' => round($latitude, 6), 'longitude' => round($longitude, 6),
                'accuracy' => (int) min(round($accuracy), 10_000_000), 'distance' => $distance,
                'status' => $isOffice ? 'APPROVED' : 'PENDING'];
            $punch['id'] = $db->insert('mobile_punches', $punch);
            if ($isOffice) {
                self::count($db, $punch);
            }
            // Only a punch that counts makes the salary out of date.
            Audit::record($db, $actor, 'MARK', $isOffice ? 'punches' : 'mobile punch', "{$employee['code']} $now",
                new: array_intersect_key($punch, ['kind' => 1, 'place' => 1, 'distance' => 1]));
            return $punch;
        });
    }

    private static function importId(Db $db): int
    {
        return (int) $db->value('SELECT id FROM punch_imports WHERE is_mobile = 1');
    }

    /** Adds a punch to those that count. The machine can have one of the same minute. */
    private static function count(Db $db, array $punch): void
    {
        $db->run('INSERT OR IGNORE INTO punches (employee_id, at, import_id) VALUES (?, ?, ?)',
            [$punch['employee_id'], $punch['at'], self::importId($db)]);
    }

    /**
     * Approves or rejects punches. A decision can be changed as long as the month is not final.
     *
     * @param list<int> $ids
     * @return int number of punches whose status has changed
     */
    public static function decide(Db $db, Actor $actor, array $ids, bool $approve, string $note): int
    {
        return $db->transaction(static function () use ($db, $actor, $ids, $approve, $note): int {
            $status = $approve ? 'APPROVED' : 'REJECTED';
            $count = 0;
            foreach (array_unique($ids) as $id) {
                $punch = $db->row('SELECT m.*, e.code FROM mobile_punches m JOIN employees e ON e.id = m.employee_id WHERE m.id = ?',
                    [$id]) ?? throw new NotFoundError('This punch does not exist.');
                if ($punch['status'] === $status) {
                    continue;
                }
                $day = substr($punch['at'], 0, 10);
                Payroll::requireOpen($db, $day, $day);
                $db->update('mobile_punches', $id, ['status' => $status, 'decided_by' => $actor->username,
                    'decided_at' => Clock::timestamp(), 'note' => $note]);
                if ($approve) {
                    self::count($db, $punch);
                } else {
                    $db->run('DELETE FROM punches WHERE employee_id = ? AND at = ? AND import_id = ?',
                        [$punch['employee_id'], $punch['at'], self::importId($db)]);
                }
                Audit::record($db, $actor, $status, 'punches', "{$punch['code']} {$punch['at']}",
                    ['status' => $punch['status']], ['status' => $status], $note);
                $count++;
            }
            return $count;
        });
    }

    /**
     * Punches with the name of the employee, newest first. Empty filters show everything.
     *
     * @param array{employee?: int, from?: string, to?: string, place?: string, status?: string} $filter
     * @return list<array>
     */
    public static function all(Db $db, array $filter, int $limit = 1000): array
    {
        $sql = 'SELECT m.*, e.name, e.code, d.name AS department FROM mobile_punches m JOIN employees e ON e.id = m.employee_id '
            . 'JOIN departments d ON d.id = e.department_id WHERE 1';
        $params = [];
        foreach (['employee' => 'm.employee_id = ?', 'from' => 'm.at >= ?', 'to' => 'm.at < ?', 'place' => 'm.place = ?',
            'status' => 'm.status = ?'] as $key => $condition) {
            if (!empty($filter[$key])) {
                $sql .= " AND $condition";
                $params[] = $key === 'to' ? Clock::addDays($filter[$key], 1) : $filter[$key];
            }
        }
        return $db->all("$sql ORDER BY m.at DESC, m.id DESC LIMIT ?", [...$params, $limit]);
    }

    public static function waiting(Db $db): int
    {
        return (int) $db->value("SELECT COUNT(*) FROM mobile_punches WHERE status = 'PENDING'");
    }

    /** "80 m" or "3.2 km" */
    public static function distanceLabel(int $metres): string
    {
        return $metres < 1000 ? "$metres m" : number_format($metres / 1000, 1) . ' km';
    }

    public static function mapLink(array $punch): string
    {
        return 'https://www.google.com/maps/search/?api=1&query=' . $punch['latitude'] . '%2C' . $punch['longitude'];
    }
}
