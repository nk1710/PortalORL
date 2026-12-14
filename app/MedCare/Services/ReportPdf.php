<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Clock;
use MedCare\Units;
use Portal\Pdf;

/** Writes a report as a PDF table on A4, across the page when it has many columns. */
final class ReportPdf
{
    private const MARGIN = 28;
    private const PADDING = 3;
    private const PORTRAIT_COLUMNS = 7;
    private const MAX_TEXT_WIDTH = 170;
    private const MIN_TEXT_WIDTH = 26;
    private const COLOURS = ['pharmacy' => ['0.97 0.93 0.93', '0.88 0.82 0.83'],
        'clinic' => ['0.91 0.97 0.96', '0.78 0.88 0.88']];
    private const NAVY = '0.12 0.10 0.42';
    private const GREY = '0.35 0.39 0.48';

    /** A value as it is printed. The heading says that amounts are in rupees. */
    private static function text(mixed $value, string $kind): string
    {
        return $value === null ? '-' : match ($kind) {
            'money' => str_replace('₹', '', Units::formatMoney((int) $value)),
            'date' => Clock::displayDate((string) $value),
            'month' => Clock::displayMonth((string) $value),
            'rate' => Units::formatRate((int) $value) . '%',
            'percent' => "$value%",
            default => (string) $value,
        };
    }

    /** Like Pdf::wrap, but words that are wider than the column are cut too. */
    private static function wrap(string $text, float $width, int $size, bool $bold): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/', trim(Pdf::text($text))) ?: [] as $word) {
            $longer = $line === '' ? $word : "$line $word";
            if (Pdf::textWidth($longer, $size, $bold) <= $width) {
                $line = $longer;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            while (strlen($word) > 1 && Pdf::textWidth($word, $size, $bold) > $width) {
                $length = strlen($word) - 1;
                while ($length > 1 && Pdf::textWidth(substr($word, 0, $length), $size, $bold) > $width) {
                    $length--;
                }
                $lines[] = substr($word, 0, $length);
                $word = substr($word, $length);
            }
            $line = $word;
        }
        return [...$lines, $line];
    }

    /** Column widths that fill the page, or null when the numbers do not fit at this size. */
    private static function widths(array $columns, array $rows, float $available, int $size): ?array
    {
        $widths = $flexible = [];
        foreach ($columns as $index => $column) {
            $isNumber = $column['numeric'] || in_array($column['kind'], ['date', 'month'], true);
            $width = 0.0;
            // A heading can wrap between words, but its words stay whole.
            foreach (explode(' ', $column['label']) as $word) {
                $width = max($width, Pdf::textWidth(Pdf::text($word), $size, true));
            }
            foreach ($rows as $row) {
                $width = max($width, Pdf::textWidth(Pdf::text($row[$index]), $size, true));
            }
            $widths[$index] = ($isNumber ? $width : min($width, self::MAX_TEXT_WIDTH)) + 2 * self::PADDING;
            $flexible[$index] = !$isNumber;
        }
        $excess = array_sum($widths) - $available;
        $flexibleSum = array_sum(array_intersect_key($widths, array_filter($flexible)));
        if ($excess <= 0) {
            // The text columns share what is left, or all columns when there is no text.
            $base = $flexibleSum ?: array_sum($widths);
            foreach ($widths as $index => $width) {
                if ($flexible[$index] || !$flexibleSum) {
                    $widths[$index] += -$excess * $width / $base;
                }
            }
            return $widths;
        }
        // Only text can become narrower, the widest columns first.
        while ($excess > 0.01) {
            $candidates = array_filter($widths, static fn (float $width, int $index): bool
                => $flexible[$index] && $width > self::MIN_TEXT_WIDTH, ARRAY_FILTER_USE_BOTH);
            if (!$candidates) {
                return null;
            }
            $widest = array_search(max($candidates), $candidates, true);
            $step = min($excess, 4, $widths[$widest] - self::MIN_TEXT_WIDTH);
            $widths[$widest] -= $step;
            $excess -= $step;
        }
        return $widths;
    }

    /**
     * @param array $report one entry of Reports::all()
     * @param array $table the result of Reports::table()
     * @param string $period such as "01-Dec-2026 to 14-Dec-2026"
     */
    public static function write(array $report, array $table, string $period, string $file): void
    {
        $columns = $report['columns'];
        $kinds = array_column($columns, 'kind');
        $format = static fn (array $row): array => array_map(self::text(...), $row, $kinds);
        $rows = array_map($format, $table['rows']);
        if ($table['total']) {
            $total = array_map(static fn (mixed $value, string $kind): string
                => $value === null ? '' : self::text($value, $kind), $table['total'], $kinds);
            $total[$table['label_index']] = $report['total_label'];
            $rows[] = $total;
        }
        $isWide = count($columns) > self::PORTRAIT_COLUMNS;
        [$pageWidth, $pageHeight] = $isWide ? [Pdf::HEIGHT, Pdf::WIDTH] : [Pdf::WIDTH, Pdf::HEIGHT];
        $available = $pageWidth - 2 * self::MARGIN;
        for ($size = $isWide ? 7 : 8; ; $size--) {
            $widths = self::widths($columns, $rows, $available, $size);
            if ($widths !== null || $size === 4) {
                break;
            }
        }
        $widths ??= array_fill(0, count($columns), $available / count($columns));
        $lineHeight = $size + 2;
        [$fill, $border] = self::COLOURS[Branches::brand()];

        $drawRow = static function (array $row, float $y, bool $bold, bool $isHeading) use (
            $columns, $widths, $size, $lineHeight, $available, $fill, $border): array {
            $cells = [];
            foreach ($row as $index => $text) {
                $cells[] = self::wrap($text, $widths[$index] - 2 * self::PADDING + 0.01, $size, $bold);
            }
            $height = $lineHeight * max(array_map(count(...), $cells)) + 5;
            $stream = Pdf::box(self::MARGIN, $y - $height, $available, $height, $bold ? $fill : '', $border);
            $x = self::MARGIN;
            foreach ($cells as $index => $lines) {
                $isRight = $columns[$index]['numeric'];
                foreach ($lines as $number => $line) {
                    // The lines are in the character set of the PDF already, so line() is not used.
                    $left = $isRight ? $x + $widths[$index] - self::PADDING - Pdf::textWidth($line, $size, $bold)
                        : $x + self::PADDING;
                    $stream .= sprintf("q %s rg BT /%s %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET Q\n",
                        $isHeading ? self::NAVY : '0.12 0.14 0.18', $bold ? 'F2' : 'F1', $size, $left,
                        $y - $lineHeight * ($number + 1), Pdf::escape($line));
                }
                $x += $widths[$index];
            }
            return [$stream, $height];
        };

        $right = $pageWidth - self::MARGIN;
        $y = $pageHeight - self::MARGIN - 8;
        $stream = Pdf::line(self::MARGIN, $y, Branches::company() . ' - ' . Branches::label(), 13, true, 'left', self::NAVY)
            . Pdf::line($right, $y, 'Printed on ' . Clock::displayDatetime(Clock::timestamp()), 8, false, 'right', self::GREY)
            . Pdf::line(self::MARGIN, $y - 18, $report['title'], 11, true)
            . Pdf::line($right, $y - 18, "$period. Amounts in rupees.", 8, false, 'right', self::GREY);
        $y -= 28;
        $heading = array_column($columns, 'label');
        $pages = [];
        [$drawing, $height] = $drawRow($heading, $y, true, true);
        $stream .= $drawing;
        $y -= $height;
        foreach ($rows as $number => $row) {
            $isTotal = $table['total'] && $number === count($rows) - 1;
            [$drawing, $height] = $drawRow($row, $y, $isTotal, false);
            if ($y - $height < self::MARGIN + 14) {
                $pages[] = $stream;
                $y = $pageHeight - self::MARGIN;
                [$stream, $height] = $drawRow($heading, $y, true, true);
                $y -= $height;
                [$drawing, $height] = $drawRow($row, $y, $isTotal, false);
            }
            $stream .= $drawing;
            $y -= $height;
        }
        if (!$rows) {
            $stream .= Pdf::line(self::MARGIN, $y - 16, 'No entries in this period.', 9);
        }
        if ($report['note']) {
            $note = Pdf::wrap($report['note'], $available, 8);
            if ($y - 14 - 10 * count($note) < self::MARGIN + 14) {
                $pages[] = $stream;
                $stream = '';
                $y = $pageHeight - self::MARGIN;
            }
            foreach ($note as $index => $line) {
                $stream .= Pdf::line(self::MARGIN, $y - ($rows ? 14 : 30) - 10 * $index, $line, 8, false, 'left', self::GREY);
            }
        }
        $pages[] = $stream;
        foreach ($pages as $index => $page) {
            $pages[$index] = $page . Pdf::line($right, self::MARGIN - 6, 'Page ' . ($index + 1) . ' of ' . count($pages),
                8, false, 'right', self::GREY);
        }
        Pdf::write($pages, [], $file, $pageWidth, $pageHeight);
    }
}
