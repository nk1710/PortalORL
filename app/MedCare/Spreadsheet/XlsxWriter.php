<?php
declare(strict_types=1);

namespace MedCare\Spreadsheet;

use MedCare\Validation;
use ZipArchive;

/** Writes one sheet with a header line as an .xlsx file. */
final class XlsxWriter
{
    /**
     * Number format of every kind of column. "0.##%" would show a whole rate as "5.%". A "code" is a number such as
     * a bank account: its whole column is text, so Excel keeps all digits when somebody types into it.
     */
    private const FORMATS = ['general' => null, 'money' => '#,##0.00', 'date' => 'd\-mmm\-yy', 'month' => 'mmm\-yy',
        'rate' => '0.##%', 'whole_rate' => '0%', 'percent' => '0.00', 'code' => '@'];

    private string $rows = '';
    private int $count = 0;
    /** @var list<int> */
    private array $widths = [];

    /** @param list<array{label: string, kind: string}> $columns */
    public function __construct(private string $title, private array $columns)
    {
        $cells = '';
        foreach ($columns as $index => $column) {
            $cells .= $this->text($index, $column['label'], count(self::FORMATS) * 2);
            $this->widths[$index] = max(array_map('mb_strlen', explode(' ', $column['label']))) + 2;
        }
        $this->addRow($cells);
    }

    /** Adds a line. The total line is bold and has a label in one of its cells. */
    public function add(array $values, bool $isTotal = false, int $labelIndex = -1, string $label = ''): void
    {
        $cells = '';
        foreach ($values as $index => $value) {
            $cells .= $index === $labelIndex
                ? $this->text($index, $label, $this->style('general', true))
                : $this->value($index, $value, $this->columns[$index]['kind'], $isTotal);
        }
        $this->addRow($cells);
    }

    /** Adds a line of text that runs over the empty cells next to it. */
    public function note(string $text): void
    {
        $width = $this->widths[0];
        $this->addRow($this->text(0, $text, $this->style('general', false)));
        $this->widths[0] = $width;
    }

    private function addRow(string $cells): void
    {
        $this->count++;
        $this->rows .= "<row r=\"$this->count\">$cells</row>";
    }

    private function style(string $format, bool $bold): int
    {
        return (int) array_search($format, array_keys(self::FORMATS), true) + ($bold ? count(self::FORMATS) : 0);
    }

    /** Real numbers and dates, so the values can be used in Excel formulas. */
    private function value(int $index, mixed $value, string $kind, bool $bold): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($kind === 'text' || $kind === 'code') {
            return $this->text($index, Validation::string($value), $this->style($kind === 'code' ? 'code' : 'general', $bold));
        }
        $format = isset(self::FORMATS[$kind]) ? $kind : 'general';
        if ($kind === 'date' || $kind === 'month') {
            $day = new \DateTimeImmutable(substr((string) $value, 0, 10), new \DateTimeZone('UTC'));
            $number = (string) (intdiv($day->getTimestamp(), 86400) + 25569);
            $length = 9;
        } else {
            if ($kind === 'rate' && $value % 100 === 0) {
                $format = 'whole_rate';
            }
            $number = match ($kind) {
                'money' => self::shifted((int) $value, 2),
                'rate' => self::shifted((int) $value, 4),
                default => (string) $value,
            };
            $length = strlen($number);
        }
        $this->widths[$index] = max($this->widths[$index], $length + 2);
        return '<c r="' . $this->reference($index) . '" s="' . $this->style($format, $bold) . "\"><v>$number</v></c>";
    }

    /** Moves the decimal point of an integer to the left without rounding errors. */
    private static function shifted(int $value, int $places): string
    {
        $digits = str_pad((string) abs($value), $places + 1, '0', STR_PAD_LEFT);
        return ($value < 0 ? '-' : '') . substr($digits, 0, -$places) . '.' . substr($digits, -$places);
    }

    /** Text stays text, whatever it starts with. It can never become a formula. */
    private function text(int $index, string $text, int $style): string
    {
        $this->widths[$index] = max($this->widths[$index] ?? 0, mb_strlen($text) + 2);
        return '<c r="' . $this->reference($index) . "\" s=\"$style\" t=\"inlineStr\"><is><t xml:space=\"preserve\">"
            . self::escape($text) . '</t></is></c>';
    }

    private function reference(int $index): string
    {
        return Sheet::columnLetters($index) . ($this->count + 1);
    }

    private static function escape(string $text): string
    {
        // Control characters are not allowed in XML.
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function save(string $file): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The Excel file cannot be written.');
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $types = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $zip->addFromString('[Content_Types].xml', $head . "<Types xmlns=\"$package/content-types\">"
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . "<Override PartName=\"/xl/workbook.xml\" ContentType=\"$types.sheet.main+xml\"/>"
            . "<Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"$types.worksheet+xml\"/>"
            . "<Override PartName=\"/xl/styles.xml\" ContentType=\"$types.styles+xml\"/></Types>");
        $zip->addFromString('_rels/.rels', $head . "<Relationships xmlns=\"$package/relationships\">"
            . "<Relationship Id=\"rId1\" Type=\"$office/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', $head . "<Relationships xmlns=\"$package/relationships\">"
            . "<Relationship Id=\"rId1\" Type=\"$office/worksheet\" Target=\"worksheets/sheet1.xml\"/>"
            . "<Relationship Id=\"rId2\" Type=\"$office/styles\" Target=\"styles.xml\"/></Relationships>");
        $title = self::escape(mb_substr((string) preg_replace('~[\\\\/*?:\[\]]~', ' ', $this->title), 0, 31));
        $zip->addFromString('xl/workbook.xml', $head . "<workbook xmlns=\"$main\" xmlns:r=\"$office\">"
            . "<sheets><sheet name=\"$title\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->addFromString('xl/styles.xml', $head . $this->styles($main));
        $columns = '';
        foreach ($this->widths as $index => $width) {
            $number = $index + 1;
            $columns .= "<col min=\"$number\" max=\"$number\" width=\"" . min(max($width, 8), 45) . '"'
                . ($this->columns[$index]['kind'] === 'code' ? ' style="' . $this->style('code', false) . '"' : '')
                . ' customWidth="1"/>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $head . "<worksheet xmlns=\"$main\">"
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" '
            . 'state="frozen"/></sheetView></sheetViews>'
            . "<cols>$columns</cols><sheetData>$this->rows</sheetData>"
            . '<pageSetup orientation="landscape" fitToHeight="0"/></worksheet>');
        if (!$zip->close()) {
            throw new \RuntimeException('The Excel file cannot be written.');
        }
    }

    /** All formats in normal and in bold type, and at the end the style of the header. */
    private function styles(string $namespace): string
    {
        $formats = $cells = '';
        foreach (['0', '1'] as $font) {
            $id = 164;
            foreach (self::FORMATS as $format) {
                if ($format !== null && $font === '0') {
                    $formats .= "<numFmt numFmtId=\"$id\" formatCode=\"" . self::escape($format) . '"/>';
                }
                $cells .= '<xf numFmtId="' . ($format === null ? 0 : $id) . "\" fontId=\"$font\" fillId=\"0\" "
                    . 'borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>';
                $id++;
            }
        }
        $cells .= '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1">'
            . '<alignment vertical="top" wrapText="1"/></xf>';
        $font = '<sz val="11"/><name val="Calibri"/>';
        return "<styleSheet xmlns=\"$namespace\"><numFmts count=\"" . (count(self::FORMATS) - 1) . "\">$formats</numFmts>"
            . "<fonts count=\"2\"><font>$font</font><font><b/>$font</font></fonts>"
            . '<fills count="2"><fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . (count(self::FORMATS) * 2 + 1) . "\">$cells</cellXfs></styleSheet>";
    }
}
