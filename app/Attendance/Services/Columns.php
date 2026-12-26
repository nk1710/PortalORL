<?php
declare(strict_types=1);

namespace Attendance\Services;

use MedCare\BadValue;
use Attendance\Branches;
use MedCare\Spreadsheet\Sheet;

/** Finds the columns of an uploaded Excel file by their headings. */
final class Columns
{
    /**
     * Index of the first heading of the list that the file has.
     *
     * @param list<string> $names simplified headings, the best one first
     */
    public static function find(Sheet $sheet, array $names): ?int
    {
        $headers = array_map(Sheet::simplify(...), $sheet->headers);
        foreach ($names as $name) {
            $index = array_search($name, $headers, true);
            if ($index !== false) {
                return $index;
            }
        }
        return null;
    }

    /** Key of a branch from its name, or an empty text when the cell is empty or says "all". */
    public static function branch(string $text): string
    {
        $text = Sheet::simplify($text);
        if ($text === '' || $text === 'all') {
            return '';
        }
        foreach (Branches::ALL as $slug => $label) {
            if ($text === $slug || $text === Sheet::simplify($label)) {
                return $slug;
            }
        }
        throw new BadValue('The branch is not one of ' . implode(', ', Branches::ALL));
    }
}
