<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\Actor;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Services\Audit;
use MedCare\ValidationError;

/** The hospital and its clinics. Attendance that is marked within the radius of one of them counts at once. */
final class Offices
{
    private const EARTH_RADIUS = 6_371_000;

    /** @return list<array{id: int, name: string, latitude: float, longitude: float, radius: int}> */
    public static function all(Db $db): array
    {
        return $db->all('SELECT * FROM offices ORDER BY id');
    }

    /** Metres between two places. */
    public static function distance(float $latitude, float $longitude, float $otherLatitude, float $otherLongitude): int
    {
        [$a, $b] = [deg2rad($latitude), deg2rad($otherLatitude)];
        $half = sin(($b - $a) / 2) ** 2 + cos($a) * cos($b) * sin(deg2rad($otherLongitude - $longitude) / 2) ** 2;
        return (int) round(2 * self::EARTH_RADIUS * asin(min(1.0, sqrt($half))));
    }

    /** The office whose radius is nearest, with the distance to its centre in metres. */
    public static function nearest(Db $db, float $latitude, float $longitude): array
    {
        $offices = array_map(static fn (array $office): array => $office + ['distance'
            => self::distance($latitude, $longitude, (float) $office['latitude'], (float) $office['longitude'])], self::all($db));
        usort($offices, static fn (array $a, array $b): int => $a['distance'] - $a['radius'] <=> $b['distance'] - $b['radius']);
        return $offices[0];
    }

    /** @param int|null $id null adds an office */
    public static function save(Db $db, Actor $actor, ?int $id, string $name, float $latitude, float $longitude, int $radius): void
    {
        $values = ['name' => $name, 'latitude' => $latitude, 'longitude' => $longitude, 'radius' => $radius];
        $db->transaction(static function () use ($db, $actor, $id, $values): void {
            $old = $id === null ? null : self::get($db, $id);
            if ($db->row('SELECT 1 FROM offices WHERE name = ? AND id <> ?', [$values['name'], $id ?? 0])) {
                throw new ValidationError("There is already a place with the name \"{$values['name']}\".");
            }
            if ($id === null) {
                $id = $db->insert('offices', $values);
            } else {
                $db->update('offices', $id, $values);
            }
            Audit::record($db, $actor, $old === null ? 'CREATE' : 'UPDATE', 'office', $id, $old, $values);
        });
    }

    public static function delete(Db $db, Actor $actor, int $id): void
    {
        $db->transaction(static function () use ($db, $actor, $id): void {
            $old = self::get($db, $id);
            if (count(self::all($db)) === 1) {
                throw new ValidationError('At least one place is needed.');
            }
            $db->run('DELETE FROM offices WHERE id = ?', [$id]);
            Audit::record($db, $actor, 'DELETE', 'office', $id, $old);
        });
    }

    private static function get(Db $db, int $id): array
    {
        return $db->row('SELECT * FROM offices WHERE id = ?', [$id]) ?? throw new NotFoundError('This place does not exist.');
    }
}
