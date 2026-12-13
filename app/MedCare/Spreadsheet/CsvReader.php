<?php
declare(strict_types=1);

namespace MedCare\Spreadsheet;

use MedCare\Validation;
use MedCare\ValidationError;

/** Reads .csv files with commas, semicolons or tabs. */
final class CsvReader
{
    /** @return \Generator<int, list<?string>> */
    public static function rows(string $file): \Generator
    {
        $content = (string) file_get_contents($file);
        $start = substr($content, 0, 2);
        if ($start === "\xFF\xFE" || $start === "\xFE\xFF") {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', $start === "\xFF\xFE" ? 'UTF-16LE' : 'UTF-16BE');
        } elseif (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        if (str_contains($content, "\0")) {
            throw new ValidationError('This file is not a readable .csv file.');
        }
        // fgetcsv() does not know the line ends of old Mac files.
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $firstLines = implode("\n", array_slice(explode("\n", $content, 16), 0, 15));
        $delimiter = ',';
        foreach ([';', "\t"] as $candidate) {
            if (substr_count($firstLines, $candidate) > substr_count($firstLines, $delimiter)) {
                $delimiter = $candidate;
            }
        }
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $content);
        rewind($stream);
        for ($number = 1; ($values = fgetcsv($stream, null, $delimiter, '"', '')) !== false; $number++) {
            yield $number => array_map(static fn (?string $value): ?string
                => $value === null ? null : Validation::squash($value), $values);
        }
        fclose($stream);
    }
}
