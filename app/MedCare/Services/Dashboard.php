<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Clock;
use MedCare\Db;

/** Figures for the start page. */
final class Dashboard
{
    private const TOP_ITEMS = 5;
    private const TOP_DAYS = 30;

    public static function load(Db $db): array
    {
        $today = Clock::today();
        $items = array_filter(Reports::salesByItem($db, Clock::addDays($today, 1 - self::TOP_DAYS), $today),
            static fn (array $item): bool => $item['quantity'] > 0 || $item['loose'] > 0);
        return [
            'today' => Reports::summary($db, $today, $today),
            'low' => self::count($db, 'low'),
            'expiring' => self::count($db, 'expiring'),
            'top_items' => array_slice($items, 0, self::TOP_ITEMS),
            'top_days' => self::TOP_DAYS,
        ];
    }

    private static function count(Db $db, string $view): int
    {
        [$sql, $params] = Products::search($db, '', $view);
        return (int) $db->value("SELECT COUNT(*) FROM ($sql)", $params);
    }
}
