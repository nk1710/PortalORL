<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Db;

/** Application settings stored as key and value pairs. */
final class Settings
{
    public const DEFAULTS = [
        'store_name' => '',
        'store_address' => '',
        'store_phone' => '',
        'gst_number' => '',
        'default_gst_rate' => 500,
        'low_stock_level' => 10,
        'bill_discount_rate' => 0,
        'discount_editable' => false,
        'excel_mapping' => [],
    ];

    public static function get(Db $db, string $key): mixed
    {
        return self::all($db)[$key];
    }

    public static function all(Db $db): array
    {
        $values = ['store_name' => Branches::defaultStoreName()] + self::DEFAULTS;
        foreach ($db->all('SELECT key, value FROM settings') as $row) {
            // Data from the desktop application can have settings that are not used here.
            if (array_key_exists($row['key'], $values)) {
                $values[$row['key']] = json_decode($row['value'], true);
            }
        }
        foreach (Branches::contact() as $key => $value) {
            if ($values[$key] === '') {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    public static function save(Db $db, string $key, mixed $value): void
    {
        if (!array_key_exists($key, self::DEFAULTS)) {
            throw new \LogicException("Unknown setting $key");
        }
        $db->run('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)', [$key,
            json_encode(is_array($value) ? (object) $value : $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
}
