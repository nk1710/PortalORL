<?php
declare(strict_types=1);

namespace MedCare;

/** Current date and time, and how they are shown. Dates are "2026-12-31" everywhere. */
final class Clock
{
    public static function today(): string
    {
        return date('Y-m-d');
    }

    /** Local time in the format stored in the database. */
    public static function timestamp(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    }

    /** Shows an ISO date, or the date part of a timestamp, as 31-Dec-2026. */
    public static function displayDate(?string $value): string
    {
        return $value ? (new \DateTimeImmutable(substr($value, 0, 10)))->format('d-M-Y') : '';
    }

    /** Midnight stands for an unknown time, as on a bill whose date was changed. It is left out. */
    public static function displayDatetime(?string $value): string
    {
        return $value ? self::displayDate($value) . (str_ends_with($value, ' 00:00:00') ? '' : ' ' . substr($value, 11, 5)) : '';
    }

    public static function displayMonth(?string $value): string
    {
        return $value ? (new \DateTimeImmutable(substr($value, 0, 10)))->format('M-y') : '';
    }
}
