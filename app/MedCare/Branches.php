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

    /** The name of each brand. Its logo and letterhead are in assets/img/<brand>. */
    private const COMPANIES = [
        'pharmacy' => 'ORL International Pharmacy',
        'clinic' => 'ORL International Clinic',
    ];
    private const BRANDS = ['palwal' => 'pharmacy', 'arjunnagar' => 'clinic', 'crpark' => 'clinic'];

    /** Printed on bills until an admin enters something else in the settings. */
    private const CONTACTS = [
        'palwal' => [
            'store_address' => 'Asha Tower, Near Dr. Ambedkar College, New Sohna Road Palwal Haryana-121103.',
            'store_phone' => '7428122152',
        ],
        'arjunnagar' => [
            'store_address' => '19 C Basement Arjun Nagar, Near Sukhmani Hospital, Safdarjung Enclave, New Delhi-110029',
            'store_phone' => '9311449825',
        ],
        'crpark' => [
            'store_address' => 'J-1981, Near Market No 1, Below ICICI Bank, Bipin Chandra Pal Marg, CR Park, Delhi-110019',
            'store_phone' => '9311449825',
        ],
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
        return self::company($slug) . ' - ' . self::label($slug);
    }

    /** "pharmacy" or "clinic". */
    public static function brand(?string $slug = null): string
    {
        return self::BRANDS[$slug ?? self::$current];
    }

    public static function company(?string $slug = null): string
    {
        return self::COMPANIES[self::brand($slug)];
    }

    /** Known address and phone of the current branch, by settings key. */
    public static function contact(): array
    {
        return self::CONTACTS[self::$current] ?? [];
    }
}
