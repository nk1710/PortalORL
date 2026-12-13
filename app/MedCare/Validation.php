<?php
declare(strict_types=1);

namespace MedCare;

/** Parsing of user input. Every parser throws BadValue with a friendly message. */
final class Validation
{
    public const MAX_QUANTITY = 1_000_000;
    /** One crore rupees in paise. */
    private const MAX_MONEY = 1_000_000_000;
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7,
        'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /** Text of a value from a form or a spreadsheet cell. */
    public static function string(mixed $value): string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_bool($value) => $value ? 'True' : 'False',
            // The shortest text that gives the same number, such as 0.1.
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /** Joins all runs of white space into single spaces. */
    public static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public static function trim(string $text): string
    {
        return (string) preg_replace('/^\s+|\s+$/u', '', $text);
    }

    /**
     * Reads a decimal number without floating point arithmetic.
     *
     * Returns the number times 10^places, rounded half up, and whether that is exact.
     * Numbers too large for an integer are returned as the largest one.
     *
     * @return array{int, bool}
     */
    private static function decimal(mixed $value, int $places): array
    {
        $text = (string) preg_replace('/^(rs\.?|inr|₹)\s*/iu', '', self::trim(self::string($value)));
        $text = str_replace(',', '', $text);
        if (!preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?(?:e([+-]?[0-9]{1,3}))?$/iD', $text, $part)
                || $part[2] . ($part[3] ?? '') === '') {
            throw new BadValue('must be a number');
        }
        $digits = $part[2] . ($part[3] ?? '');
        $point = strlen($part[2]) + (int) ($part[4] ?? 0) + $places;
        $whole = $point > 0 ? str_pad(substr($digits, 0, $point), $point, '0') : '';
        $rest = $point > 0 ? substr($digits, $point) : str_repeat('0', -$point) . $digits;
        $whole = ltrim($whole, '0');
        $sign = $part[1] === '-' ? -1 : 1;
        if (strlen($whole) > 17) {
            return [$sign * PHP_INT_MAX, true];
        }
        $number = (int) $whole + ($rest !== '' && $rest[0] >= '5' ? 1 : 0);
        return [$sign * $number, trim($rest, '0') === ''];
    }

    /** Parses rupees into paise. */
    public static function money(mixed $value, bool $allowZero = false): int
    {
        [$paise] = self::decimal($value, 2);
        if ($paise < 0 || ($paise === 0 && !$allowZero)) {
            throw new BadValue('must be a positive number');
        }
        if ($paise > self::MAX_MONEY) {
            throw new BadValue('is too large');
        }
        return $paise;
    }

    public static function int(mixed $value, int $minimum = 0, int $maximum = self::MAX_QUANTITY): int
    {
        [$number, $exact] = self::decimal($value, 0);
        if (!$exact) {
            throw new BadValue('must be a whole number');
        }
        if ($number < $minimum || $number > $maximum) {
            throw new BadValue("must be between $minimum and $maximum");
        }
        return $number;
    }

    /** Parses a percentage such as "12" or "12.5%" into hundredths of a percent. */
    public static function rate(mixed $value): int
    {
        [$rate, $exact] = self::decimal(rtrim(self::trim(self::string($value)), '%'), 2);
        if ($rate < 0 || $rate > 10_000) {
            throw new BadValue('must be between 0 and 100');
        }
        if (!$exact) {
            throw new BadValue('can have at most 2 decimal places');
        }
        return $rate;
    }

    /** Parses a full date. Day comes before month, as is usual in India. */
    public static function date(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = self::trim(self::string($value));
        $found = [0, 0, 0];
        if (preg_match('/^([0-9]{4})-([0-9]{1,2})-([0-9]{1,2})(\s+[0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2})?$/D', $text, $p)) {
            $found = [$p[1], $p[2], $p[3]];
        } elseif (preg_match('~^([0-9]{1,2})([/.-])([0-9]{1,2})\2([0-9]{4})$~D', $text, $p)
                || preg_match('~^([0-9]{1,2})([/-])([0-9]{1,2})\2([0-9]{2})$~D', $text, $p)) {
            $found = [self::year($p[4]), $p[3], $p[1]];
        } elseif (preg_match('/^([0-9]{1,2})-([a-z]{3})-([0-9]{4}|[0-9]{2})$/iD', $text, $p)
                || preg_match('/^([0-9]{1,2})\s+([a-z]{3})\s+([0-9]{4})$/iD', $text, $p)) {
            $found = [self::year($p[3]), self::month($p[2]), $p[1]];
        }
        [$year, $month, $day] = array_map('intval', $found);
        if ($year < 1 || !checkdate($month, $day, $year)) {
            throw new BadValue('is not a valid date');
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /** Parses an expiry date. Month-only values mean the last day of that month. */
    public static function expiry(mixed $value): string
    {
        try {
            return self::date($value);
        } catch (BadValue $error) {
            $text = self::trim(self::string($value));
            $year = $month = 0;
            if (preg_match('~^([0-9]{1,2})[/-]([0-9]{4}|[0-9]{2})$~D', $text, $p)) {
                [$year, $month] = [self::year($p[2]), (int) $p[1]];
            } elseif (preg_match('/^([0-9]{4})-([0-9]{1,2})$/D', $text, $p)) {
                [$year, $month] = [(int) $p[1], (int) $p[2]];
            } elseif (preg_match('~^([a-z]{3})(?:[/-]|\s+)([0-9]{4}|[0-9]{2})$~iD', $text, $p)
                    || preg_match('/^(january|february|march|april|may|june|july|august|september|october'
                        . '|november|december)\s+([0-9]{4})$/iD', $text, $p)) {
                [$year, $month] = [self::year($p[2]), self::month($p[1])];
            }
            if ($year < 1 || $month < 1 || $month > 12) {
                throw $error;
            }
            return (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('Y-m-t');
        }
    }

    private static function month(string $name): int
    {
        return self::MONTHS[strtolower(substr($name, 0, 3))] ?? 0;
    }

    private static function year(string $digits): int
    {
        $year = (int) $digits;
        return strlen($digits) === 2 ? $year + ($year < 69 ? 2000 : 1900) : $year;
    }

    /** Normalises an Indian phone number to 10 digits. */
    public static function phone(mixed $value): string
    {
        $digits = (string) preg_replace('/[\s()+.-]/u', '', self::string($value));
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (!preg_match('/^[0-9]{10}$/D', $digits)) {
            throw new BadValue('must be a 10 digit number');
        }
        return $digits;
    }

    /** HSN codes have 4, 6 or 8 digits. */
    public static function hsn(mixed $value): string
    {
        $text = self::trim(self::string($value));
        if (!preg_match('/^[0-9]{4}([0-9]{2}){0,2}$/D', $text)) {
            throw new BadValue('must have 4, 6 or 8 digits');
        }
        return $text;
    }
}
