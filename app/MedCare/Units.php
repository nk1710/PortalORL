<?php
declare(strict_types=1);

namespace MedCare;

/**
 * Money, GST and margin arithmetic.
 *
 * Money is an integer number of paise. GST rates are integers in hundredths of a
 * percent, so 5% is 500. Integer arithmetic keeps every total exact.
 */
final class Units
{
    public const RATE_SCALE = 10_000;

    /** Divides two integers and rounds halves up. Inputs must not be negative. */
    public static function divideHalfUp(int $numerator, int $denominator): int
    {
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }

    /** Rounds a non-negative amount to whole rupees, halves up. */
    public static function roundToRupee(int $paise): int
    {
        return self::divideHalfUp($paise, 100) * 100;
    }

    /** Splits a GST-inclusive amount into [taxable amount, GST]. */
    public static function splitGst(int $amount, int $rate): array
    {
        $taxable = self::divideHalfUp($amount * self::RATE_SCALE, self::RATE_SCALE + $rate);
        return [$taxable, $amount - $taxable];
    }

    public static function addGst(int $price, int $rate): int
    {
        return self::divideHalfUp($price * (self::RATE_SCALE + $rate), self::RATE_SCALE);
    }

    /** Margin in paise, or null when one of the prices is not known. */
    public static function marginAmount(?int $selling, ?int $purchase): ?int
    {
        return $selling === null || $purchase === null ? null : $selling - $purchase;
    }

    /** Margin as a percentage of the purchase price such as "12.50", or null without a cost. */
    public static function marginPercent(?int $selling, ?int $purchase): ?string
    {
        if ($selling === null || $purchase === null || $purchase <= 0) {
            return null;
        }
        $margin = $selling - $purchase;
        $hundredths = self::divideHalfUp(abs($margin) * 10_000, $purchase);
        return self::rupees($margin < 0 ? -$hundredths : $hundredths);
    }

    /** Splits a total in proportion to weights; the parts always add up to the total. */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $parts = [];
        $runningWeight = $runningTotal = 0;
        foreach ($weights as $weight) {
            $runningWeight += $weight;
            $target = $sum === 0 ? 0 : self::divideHalfUp($total * $runningWeight, $sum);
            $parts[] = $target - $runningTotal;
            $runningTotal = $target;
        }
        return $parts;
    }

    /**
     * Price of some units when the price is for a whole pack. Calculated from the pack
     * price in one step, so all units of a pack cost exactly as much as the pack.
     */
    public static function share(?int $packPrice, int $units, int $packUnits): ?int
    {
        return $packPrice === null ? null : self::divideHalfUp($packPrice * $units, $packUnits);
    }

    /** "4", "4 + 5 loose" or "5 loose". */
    public static function stockText(int $packs, int $loose): string
    {
        return match (true) {
            !$loose => (string) $packs,
            !$packs => "$loose loose",
            default => "$packs + $loose loose",
        };
    }

    /**
     * The number of tablets that a pack size such as "10 tablets", "10's" or "1x15"
     * seems to mean, or null. Only a suggestion: a person has to confirm it.
     */
    public static function guessPackUnits(string $packSize): ?int
    {
        $found = preg_match('/^\s*(?:1\s*[x*]\s*)?([0-9]{1,3})\s*(?:[\'’]?s|tab[a-z]*|cap[a-z]*|goli)?\.?\s*$/iu',
            $packSize, $part);
        return $found && (int) $part[1] > 1 ? (int) $part[1] : null;
    }

    /** Formats paise as a plain number, for form fields and CSV files. */
    public static function rupees(?int $paise): string
    {
        if ($paise === null) {
            return '';
        }
        return ($paise < 0 ? '-' : '') . intdiv(abs($paise), 100) . sprintf('.%02d', abs($paise) % 100);
    }

    /** Formats paise with the rupee sign and Indian digit grouping. */
    public static function formatMoney(?int $paise): string
    {
        if ($paise === null) {
            return '';
        }
        $whole = (string) intdiv(abs($paise), 100);
        $groups = substr($whole, -3);
        for ($rest = substr($whole, 0, -3); $rest !== ''; $rest = substr($rest, 0, -2)) {
            $groups = substr($rest, -2) . ",$groups";
        }
        return ($paise < 0 ? '-' : '') . "₹$groups" . sprintf('.%02d', abs($paise) % 100);
    }

    /** Formats 1250 as "12.5". */
    public static function formatRate(?int $rate): string
    {
        return $rate === null ? '' : rtrim(rtrim(sprintf('%d.%02d', intdiv($rate, 100), $rate % 100), '0'), '.');
    }
}
