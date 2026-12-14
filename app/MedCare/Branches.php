<?php
declare(strict_types=1);

namespace MedCare;

/** Locations that share the portal with separate pharmacy data and staff. */
final class Branches
{
    public const DEFAULT = 'palwal';

    /** @var array<string, string> */
    public const ALL = [
        'palwal' => 'Palwal',
        'arjunnagar' => 'Arjun Nagar',
        'crpark' => 'CR Park',
    ];

    private static string $current = self::DEFAULT;

    public static function exists(string $slug): bool
    {
        return isset(self::ALL[$slug]);
    }

    public static function setCurrent(string $slug): void
    {
        if (!self::exists($slug)) {
            throw new \InvalidArgumentException("Unknown branch: $slug");
        }
        self::$current = $slug;
    }

    public static function current(): string
    {
        return self::$current;
    }

    public static function label(?string $slug = null): string
    {
        $slug ??= self::$current;
        return self::ALL[$slug] ?? throw new \InvalidArgumentException("Unknown branch: $slug");
    }

    public static function defaultStoreName(?string $slug = null): string
    {
        return 'ORL International Hospital - ' . self::label($slug);
    }
}
