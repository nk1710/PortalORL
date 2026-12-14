<?php
declare(strict_types=1);

namespace Attendance;

use MedCare\BadValue;
use MedCare\Clock;

/** Calendar months as "2026-12", and times of a day as "20:05". */
final class Month
{
    public static function current(): string
    {
        return substr(Clock::today(), 0, 7);
    }

    public static function isValid(string $month): bool
    {
        return preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $month) === 1;
    }

    /** The month of a page address, or the current one. */
    public static function from(string $value): string
    {
        return self::isValid($value) ? $value : self::current();
    }

    public static function parse(mixed $value): string
    {
        return is_string($value) && self::isValid($value) ? $value : throw new BadValue('is not a valid month');
    }

    public static function add(string $month, int $count): string
    {
        $number = (int) substr($month, 0, 4) * 12 + (int) substr($month, 5) - 1 + $count;
        return sprintf('%04d-%02d', intdiv($number, 12), $number % 12 + 1);
    }

    public static function first(string $month): string
    {
        return "$month-01";
    }

    public static function last(string $month): string
    {
        return (new \DateTimeImmutable("$month-01"))->format('Y-m-t');
    }

    public static function days(string $month): int
    {
        return (int) substr(self::last($month), 8);
    }

    /** "December 2026" */
    public static function name(string $month): string
    {
        return (new \DateTimeImmutable("$month-01"))->format('F Y');
    }

    public static function time(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/D', trim($value), $part)) {
            throw new BadValue('is not a valid time');
        }
        return sprintf('%02d:%s', (int) $part[1], $part[2]);
    }
}
