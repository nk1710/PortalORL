<?php
declare(strict_types=1);

namespace Attendance;

/** Branches where employees work. The pharmacy has its own list, because not every branch has a pharmacy. */
final class Branches
{
    /** @var array<string, string> */
    public const ALL = ['jasola' => 'Jasola', 'crpark' => 'CR Park', 'arjunnagar' => 'Arjun Nagar', 'palwal' => 'Palwal'];

    public static function exists(string $slug): bool
    {
        return isset(self::ALL[$slug]);
    }

    /** An employee can be without a branch, which gives an empty text. */
    public static function label(string $slug): string
    {
        return self::ALL[$slug] ?? $slug;
    }
}
