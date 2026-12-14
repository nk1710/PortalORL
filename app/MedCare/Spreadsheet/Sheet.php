<?php
declare(strict_types=1);

namespace MedCare\Spreadsheet;

use MedCare\Validation;
use MedCare\ValidationError;

/** The first sheet of an uploaded .xlsx, .xls or .csv file. */
final class Sheet
{
    public const FILE_TYPES = ['xlsx', 'xls', 'csv'];
    private const MAX_ROWS = 20_000;
    private const HEADER_SEARCH_ROWS = 15;

    /**
     * @param list<string> $headers
     * @param array<int, array> $rows row number in the file => cell values
     * @param list<array> $titles rows above the header
     */
    private function __construct(public readonly array $headers, public readonly array $rows,
                                 public readonly array $titles)
    {
    }

    /** Reduces a header to letters and digits for comparison. */
    public static function simplify(string $header): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($header));
    }

    /**
     * Reads the first sheet.
     *
     * Exported files often start with title lines. The header is therefore the one
     * of the first rows that has the most known column names.
     *
     * @param list<string> $knownHeaders simplified names
     */
    public static function read(string $file, array $knownHeaders): self
    {
        $reader = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'xlsx' => XlsxReader::rows($file),
            'xls' => XlsReader::rows($file),
            default => CsvReader::rows($file),
        };
        $rows = [];
        foreach ($reader as $number => $values) {
            foreach ($values as $value) {
                if ($value !== null && $value !== '') {
                    $rows[$number] = $values;
                    break;
                }
            }
            if (count($rows) > self::MAX_ROWS) {
                throw new ValidationError('The file has more than ' . self::MAX_ROWS . ' rows. Please split it.');
            }
        }
        if (!$rows) {
            throw new ValidationError('The file is empty.');
        }

        $known = array_flip($knownHeaders);
        $headerIndex = $index = 0;
        $best = -1;
        foreach (array_slice($rows, 0, self::HEADER_SEARCH_ROWS) as $values) {
            $score = count(array_filter($values, static fn (mixed $value): bool
                => isset($known[self::simplify(Validation::string($value))])));
            if ($score > $best) {
                [$best, $headerIndex] = [$score, $index];
            }
            $index++;
        }
        $headers = [];
        foreach (array_slice($rows, $headerIndex, 1)[0] as $column => $value) {
            $headers[] = $value === null || $value === ''
                ? 'Column ' . self::columnLetters($column) : Validation::string($value);
        }
        $data = array_slice($rows, $headerIndex + 1, null, true);
        if (!$data) {
            throw new ValidationError('The first sheet has no data rows.');
        }
        return new self($headers, $data, array_slice($rows, 0, $headerIndex));
    }

    /** 0 is A, 25 is Z, 26 is AA. */
    public static function columnLetters(int $index): string
    {
        $letters = '';
        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $letters = chr(65 + ($index - 1) % 26) . $letters;
        }
        return $letters;
    }

    /** The number format without colours, conditions and fixed text, in lower case. */
    private static function plainFormat(string $format): string
    {
        return strtolower((string) preg_replace('/\[[^\]]*\]|"[^"]*"|\\\\./', '', $format));
    }

    /**
     * Turns a number of a cell into what Excel shows: a percentage, a date or a number.
     *
     * @param bool $since1904 dates of some old Mac files count from 1904
     */
    public static function number(float|int $value, string $format, bool $since1904): mixed
    {
        $format = self::plainFormat($format);
        if ($format !== 'general' && $format !== '' && preg_match('/[dmyhs]/', $format) && $value >= 0
                && $value < 2_958_466) {
            return self::date((float) $value, $format, $since1904);
        }
        if (str_contains($format, '%')) {
            $value = round($value * 100, 6); // Excel stores 5% as 0.05
        }
        return is_float($value) && floor($value) === $value && abs($value) < 9e18 ? (int) $value : $value;
    }

    private static function date(float $value, string $format, bool $since1904): \DateTimeImmutable|string
    {
        // Excel counts a 29 February 1900 that never existed.
        $epoch = $since1904 ? '1904-01-01' : ($value < 60 ? '1899-12-31' : '1899-12-30');
        $date = (new \DateTimeImmutable($epoch, new \DateTimeZone('UTC')))
            ->modify('+' . (int) floor($value) . ' days')
            ->modify('+' . (int) round(($value - floor($value)) * 86400) . ' seconds');
        // Excel turns "Mar-27" into 1 March; it means the end of that month.
        return $date->format('j') === '1' && !str_contains($format, 'd') ? $date->format('m/Y') : $date;
    }

    /** Formats that Excel does not write into the file, by their number. */
    public static function builtInFormat(int $id): string
    {
        return match (true) {
            $id === 9, $id === 10 => '0%',
            $id === 14, $id === 15, $id === 16, $id === 22 => 'd/m/yy',
            $id === 17 => 'mmm-yy',
            $id >= 18 && $id <= 21, $id >= 45 && $id <= 47 => 'h:mm:ss',
            default => 'general',
        };
    }
}
