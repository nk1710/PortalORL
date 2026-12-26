<?php
declare(strict_types=1);

namespace Attendance;

use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Validation;

/** Parsers for personal data of an employee. Every parser throws BadValue with a friendly message. */
final class Personal
{
    /** Longest number that Excel keeps exactly. It replaces the digits behind it with zeros. */
    private const EXCEL_DIGITS = 15;

    /** Letters and digits in capitals, without spaces, dots and dashes. */
    private static function compact(mixed $value): string
    {
        return strtoupper((string) preg_replace('/[\s.\-]+/u', '', Validation::string($value)));
    }

    public static function pan(mixed $value): string
    {
        $text = self::compact($value);
        return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D', $text) ? $text
            : throw new BadValue('must have 5 letters, 4 digits and 1 letter, such as ABCDE1234F');
    }

    /** 12 digits, or a masked number such as XXXXXXXX1234. */
    public static function aadhaar(mixed $value): string
    {
        $text = str_replace('*', 'X', self::compact($value));
        return preg_match('/^([0-9]{12}|X{8}[0-9]{4})$/D', $text) ? $text : throw new BadValue('must have 12 digits');
    }

    public static function pin(mixed $value): string
    {
        $text = self::compact($value);
        return preg_match('/^[1-9][0-9]{5}$/D', $text) ? $text : throw new BadValue('must have 6 digits');
    }

    public static function email(mixed $value): string
    {
        $text = Validation::trim(Validation::string($value));
        return filter_var($text, FILTER_VALIDATE_EMAIL) !== false && strlen($text) <= 100 ? $text
            : throw new BadValue('is not a valid e-mail address');
    }

    public static function ifsc(mixed $value): string
    {
        $text = self::compact($value);
        return preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $text) ? $text
            : throw new BadValue('must have 11 letters and digits, such as SBIN0001234');
    }

    public static function bankAccount(mixed $value): string
    {
        if ((is_int($value) || is_float($value)) && strlen(sprintf('%.0f', $value)) > self::EXCEL_DIGITS) {
            throw new BadValue('is a number with more than 15 digits, and Excel has changed its last digits. '
                . 'Please format the column as text and enter it again');
        }
        $text = self::compact($value);
        return preg_match('/^[A-Z0-9]{5,30}$/D', $text) ? $text : throw new BadValue('must have at least 5 digits');
    }

    public static function birthday(mixed $value): string
    {
        $day = Validation::date($value);
        $age = Clock::daysBetween($day, Clock::today()) / 365.25;
        return $age >= 14 && $age <= 100 ? $day : throw new BadValue('is not a possible date of birth');
    }

    public static function gender(mixed $value): string
    {
        return match (strtolower(self::compact($value))) {
            'f', 'female', 'woman', 'lady', 'w' => 'Female',
            'm', 'male', 'man', 'gents' => 'Male',
            'o', 'other', 'others', 'transgender' => 'Other',
            default => throw new BadValue('must be Male, Female or Other'),
        };
    }
}
