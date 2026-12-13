<?php
declare(strict_types=1);

namespace MedCare\Spreadsheet;

use MedCare\Validation;
use MedCare\ValidationError;

/**
 * Reads the first sheet of old .xls files (Excel 97 to 2003).
 *
 * Such a file is a small file system (OLE2). Its "Workbook" stream is a list of
 * records (BIFF8): number, length and data. Only the records with cell values are used.
 */
final class XlsReader
{
    private const END_OF_CHAIN = 0xFFFFFFF0; // this and higher numbers are not sectors
    private const MAX_COLUMNS = 500;

    /** @var list<string> */
    private array $strings = [];
    /** @var array<int, string> */
    private array $formats = [];
    /** @var list<int> format number of every cell style */
    private array $styles = [];
    private bool $since1904 = false;

    private function __construct(private string $data)
    {
    }

    /** @return \Generator<int, list<mixed>> */
    public static function rows(string $file): \Generator
    {
        try {
            $reader = new self(self::workbookStream((string) file_get_contents($file)));
            $rows = $reader->readCells($reader->readGlobals());
        } catch (\UnexpectedValueException | \ErrorException | \ValueError) {
            throw new ValidationError('This file is not a readable .xls file. Please open it in Excel and '
                . 'save it as .xlsx.');
        }
        ksort($rows);
        foreach ($rows as $row => $cells) {
            yield $row + 1 => array_replace(array_fill(0, max(array_keys($cells)) + 1, null), $cells);
        }
    }

    private static function fail(string $reason): never
    {
        throw new \UnexpectedValueException($reason);
    }

    private static function u16(string $data, int $offset): int
    {
        return unpack('v', $data, $offset)[1];
    }

    private static function u32(string $data, int $offset): int
    {
        return unpack('V', $data, $offset)[1];
    }

    // --- File system ---------------------------------------------------------

    private static function workbookStream(string $file): string
    {
        if (strlen($file) < 1536 || !str_starts_with($file, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            self::fail('not an OLE2 file');
        }
        $sectorSize = 1 << self::u16($file, 30);
        $miniSize = 1 << self::u16($file, 32);
        if ($sectorSize < 512 || $sectorSize > 4096 || $miniSize !== 64) {
            self::fail('unknown sector size');
        }
        $sector = static fn (int $number): string => str_pad(
            substr($file, ($number + 1) * $sectorSize, $sectorSize), $sectorSize, "\0");

        // The table that tells which sector follows which one.
        $tableSectors = array_values(unpack('V109', $file, 76));
        $next = self::u32($file, 68);
        for ($count = self::u32($file, 72); $count > 0 && $next < self::END_OF_CHAIN; $count--) {
            $numbers = array_values(unpack('V*', $sector($next)));
            $next = array_pop($numbers);
            array_push($tableSectors, ...$numbers);
        }
        $table = '';
        foreach ($tableSectors as $number) {
            if ($number < self::END_OF_CHAIN) {
                $table .= $sector($number);
            }
        }
        $table = array_values(unpack('V*', $table));
        $stream = static function (int $start, array $table, \Closure $read): string {
            $data = '';
            for ($steps = count($table); $start < self::END_OF_CHAIN; $steps--) {
                if ($steps <= 0 || !isset($table[$start])) {
                    self::fail('broken sector chain');
                }
                $data .= $read($start);
                $start = $table[$start];
            }
            return $data;
        };

        $directory = $stream(self::u32($file, 48), $table, $sector);
        $entries = [];
        foreach (str_split($directory, 128) as $entry) {
            if (strlen($entry) === 128) {
                $name = substr($entry, 0, max(0, min(64, self::u16($entry, 64)) - 2));
                $entries[mb_convert_encoding($name, 'UTF-8', 'UTF-16LE')]
                    ??= [self::u32($entry, 116), self::u32($entry, 120)];
            }
        }
        [$start, $size] = $entries['Workbook'] ?? self::fail('no Excel 97 workbook');
        if ($size >= self::u32($file, 56)) {
            return substr($stream($start, $table, $sector), 0, $size);
        }
        // Small streams are kept in pieces of 64 bytes inside another stream.
        $mini = $stream($entries['Root Entry'][0], $table, $sector);
        $miniTable = array_values(unpack('V*', $stream(self::u32($file, 60), $table, $sector)));
        return substr($stream($start, $miniTable,
            static fn (int $number): string => substr($mini, $number * $miniSize, $miniSize)), 0, $size);
    }

    // --- Records ---------------------------------------------------------------

    /** @return \Generator<array{int, string}> record number and data */
    private function records(int $offset): \Generator
    {
        $end = strlen($this->data);
        while ($offset + 4 <= $end) {
            $length = self::u16($this->data, $offset + 2);
            yield [self::u16($this->data, $offset), substr($this->data, $offset + 4, $length)];
            $offset += 4 + $length;
        }
    }

    /** Reads texts and number formats. Returns the position of the first worksheet. */
    private function readGlobals(): int
    {
        $sheet = null;
        $texts = [];
        $inTexts = false;
        foreach ($this->records(0) as $index => [$number, $data]) {
            if ($index === 0 && ($number !== 0x0809 || self::u16($data, 0) !== 0x0600)) {
                self::fail('not Excel 97 or later');
            }
            $inTexts = $number === 0x00FC || ($inTexts && $number === 0x003C);
            if ($inTexts) {
                $texts[] = $data;
            } elseif ($number === 0x002F) {
                self::fail('the file has a password');
            } elseif ($number === 0x0022) {
                $this->since1904 = self::u16($data, 0) === 1;
            } elseif ($number === 0x041E) {
                $this->formats[self::u16($data, 0)] = self::unicode($data, 2);
            } elseif ($number === 0x00E0) {
                $this->styles[] = self::u16($data, 2);
            } elseif ($number === 0x0085 && ord($data[5]) === 0) {
                $sheet ??= self::u32($data, 0);
            } elseif ($number === 0x000A) {
                break;
            }
        }
        if ($texts) {
            $this->readTexts($texts);
        }
        return $sheet ?? self::fail('no worksheet');
    }

    /** A text with a length of two bytes, as in LABEL, FORMAT and STRING records. */
    private static function unicode(string $data, int $offset): string
    {
        $length = self::u16($data, $offset);
        $flags = ord($data[$offset + 2]);
        $offset += 3 + ($flags & 8 ? 2 : 0) + ($flags & 4 ? 4 : 0);
        return $flags & 1
            ? mb_convert_encoding(substr($data, $offset, $length * 2), 'UTF-8', 'UTF-16LE')
            : mb_convert_encoding(substr($data, $offset, $length), 'UTF-8', 'ISO-8859-1');
    }

    /**
     * Reads the table of all texts. It is spread over several records, and a text can
     * be cut in the middle. The rest then starts with a new byte of flags.
     *
     * @param list<string> $parts
     */
    private function readTexts(array $parts): void
    {
        $part = 0;
        $offset = 8;
        $take = static function (int $length) use ($parts, &$part, &$offset): string {
            $result = '';
            while ($length > 0) {
                if ($offset >= strlen($parts[$part])) {
                    $offset = 0;
                    if (!isset($parts[++$part])) {
                        self::fail('texts are cut off');
                    }
                }
                $piece = substr($parts[$part], $offset, $length);
                $offset += strlen($piece);
                $length -= strlen($piece);
                $result .= $piece;
            }
            return $result;
        };
        for ($count = self::u32($parts[0], 4); $count > 0; $count--) {
            $length = self::u16($take(2), 0);
            $flags = ord($take(1));
            $runs = $flags & 8 ? self::u16($take(2), 0) : 0;
            $extra = $flags & 4 ? self::u32($take(4), 0) : 0;
            $text = '';
            while ($length > 0) {
                if ($offset >= strlen($parts[$part])) {
                    $flags = ord($take(1));
                }
                $size = $flags & 1 ? 2 : 1;
                $letters = min($length, intdiv(strlen($parts[$part]) - $offset, $size));
                if ($letters === 0) {
                    self::fail('texts are cut off');
                }
                $text .= mb_convert_encoding($take($letters * $size), 'UTF-8', $size === 2 ? 'UTF-16LE' : 'ISO-8859-1');
                $length -= $letters;
            }
            $take($runs * 4 + $extra);
            $this->strings[] = $text;
        }
    }

    /** @return array<int, array<int, mixed>> row => column => value */
    private function readCells(int $offset): array
    {
        $rows = [];
        $depth = 0;
        $waiting = null; // a formula whose text follows in another record
        $set = static function (int $row, int $column, mixed $value) use (&$rows): void {
            if ($column < self::MAX_COLUMNS) {
                $rows[$row][$column] = $value;
            }
        };
        foreach ($this->records($offset) as [$number, $data]) {
            if ($number === 0x0809) {
                $depth++;
                continue;
            }
            if ($number === 0x000A) {
                if (--$depth <= 0) {
                    break;
                }
                continue;
            }
            if ($depth > 1) {
                continue; // a chart inside the sheet
            }
            if ($number === 0x0207) {
                if ($waiting) {
                    $set($waiting[0], $waiting[1], Validation::squash(self::unicode($data, 0)));
                    $waiting = null;
                }
                continue;
            }
            if (!in_array($number, [0x00FD, 0x0203, 0x027E, 0x00BD, 0x0204, 0x00D6, 0x0006, 0x0205], true)) {
                continue;
            }
            [$row, $column, $style] = [self::u16($data, 0), self::u16($data, 2), self::u16($data, 4)];
            switch ($number) {
                case 0x00FD:
                    $set($row, $column, Validation::squash($this->strings[self::u32($data, 6)] ?? ''));
                    break;
                case 0x0204:
                case 0x00D6:
                    $set($row, $column, Validation::squash(self::unicode($data, 6)));
                    break;
                case 0x0203:
                    $set($row, $column, $this->number(unpack('e', $data, 6)[1], $style));
                    break;
                case 0x027E:
                    $set($row, $column, $this->number(self::compact($data, 6), $style));
                    break;
                case 0x00BD:
                    for ($position = 4; $position + 8 <= strlen($data); $position += 6, $column++) {
                        $set($row, $column, $this->number(self::compact($data, $position + 2),
                            self::u16($data, $position)));
                    }
                    break;
                case 0x0205:
                    $set($row, $column, ord($data[7]) ? null : ord($data[6]));
                    break;
                case 0x0006:
                    $waiting = null;
                    if (self::u16($data, 12) !== 0xFFFF) {
                        $set($row, $column, $this->number(unpack('e', $data, 6)[1], $style));
                    } elseif (ord($data[6]) === 0) {
                        $waiting = [$row, $column];
                    } elseif (ord($data[6]) === 1) {
                        $set($row, $column, ord($data[8]));
                    }
                    break;
            }
        }
        return $rows;
    }

    private function number(float|int $value, int $style): mixed
    {
        $id = $this->styles[$style] ?? 0;
        return Sheet::number($value, $this->formats[$id] ?? Sheet::builtInFormat($id), $this->since1904);
    }

    /** A number in four bytes: either an integer or the upper half of a floating point number. */
    private static function compact(string $data, int $offset): float|int
    {
        $bits = self::u32($data, $offset);
        if ($bits & 2) {
            $value = $bits >> 2;
            $value -= $bits & 0x80000000 ? 0x40000000 : 0;
        } else {
            $value = unpack('e', "\0\0\0\0" . pack('V', $bits & 0xFFFFFFFC))[1];
        }
        return $bits & 1 ? $value / 100 : $value;
    }
}
