<?php
declare(strict_types=1);

namespace MedCare\Spreadsheet;

use MedCare\Validation;
use MedCare\ValidationError;
use XMLReader;
use ZipArchive;

/** Reads the first sheet of .xlsx files, which are zipped XML files. */
final class XlsxReader
{
    /** Protects the server from small files that unpack to a huge size. */
    private const MAX_PART_BYTES = 150_000_000;
    private const MAX_COLUMNS = 500;

    private ZipArchive $zip;
    /** @var list<string> */
    private array $strings = [];
    /** @var list<string> number format of every cell style */
    private array $formats = [];
    private bool $since1904 = false;

    /** @return \Generator<int, list<mixed>> */
    public static function rows(string $file): \Generator
    {
        $reader = new self();
        try {
            $reader->zip = new ZipArchive();
            if ($reader->zip->open($file, ZipArchive::RDONLY) !== true) {
                throw new \UnexpectedValueException('not a zip file');
            }
            $sheet = $reader->firstSheet();
            $reader->readStrings();
            $reader->readFormats();
            yield from $reader->readSheet($sheet);
        } catch (\UnexpectedValueException | \ErrorException | \ValueError) {
            throw new ValidationError('This file is not a readable .xlsx file.');
        }
    }

    private function part(string $name, bool $required = true): ?XMLReader
    {
        $info = $this->zip->statName($name);
        if ($info === false && !$required) {
            return null;
        }
        if ($info === false || $info['size'] > self::MAX_PART_BYTES) {
            throw new \UnexpectedValueException("$name is missing or too large");
        }
        // Without a length, only the size that was checked above is reserved in memory.
        $xml = $this->zip->getFromName($name);
        if ($xml === false || $xml === '') {
            throw new \UnexpectedValueException("$name cannot be read");
        }
        return XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)
            ?: throw new \UnexpectedValueException("$name is not XML");
    }

    /** Path of the first worksheet inside the zip file. */
    private function firstSheet(): string
    {
        $targets = [];
        $relations = $this->part('xl/_rels/workbook.xml.rels');
        while ($relations->read()) {
            if ($relations->nodeType === XMLReader::ELEMENT && $relations->localName === 'Relationship'
                    && str_ends_with((string) $relations->getAttribute('Type'), '/worksheet')) {
                $targets[$relations->getAttribute('Id')] = (string) $relations->getAttribute('Target');
            }
        }
        $first = null;
        $workbook = $this->part('xl/workbook.xml');
        while ($workbook->read()) {
            if ($workbook->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($workbook->localName === 'workbookPr') {
                $this->since1904 = in_array($workbook->getAttribute('date1904'), ['1', 'true'], true);
            } elseif ($workbook->localName === 'sheet') {
                $first ??= $targets[self::relationId($workbook)] ?? null;
            }
        }
        if ($first === null) {
            throw new \UnexpectedValueException('no worksheet');
        }
        return $first[0] === '/' ? substr($first, 1) : "xl/$first";
    }

    /** The r:id attribute, whatever prefix the file uses for its namespace. */
    private static function relationId(XMLReader $element): string
    {
        $id = '';
        while ($element->moveToNextAttribute()) {
            if ($element->localName === 'id' && $element->prefix !== '') {
                $id = $element->value;
            }
        }
        $element->moveToElement();
        return $id;
    }

    private function readStrings(): void
    {
        $reader = $this->part('xl/sharedStrings.xml', false);
        while ($reader?->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $this->strings[] = self::text($reader);
            }
        }
    }

    /** All text below an element, without the pronunciation help of Asian languages. */
    private static function text(XMLReader $reader): string
    {
        $text = '';
        if ($reader->isEmptyElement) {
            return $text;
        }
        $end = $reader->depth;
        $inText = $inPhonetic = false;
        while ($reader->read() && $reader->depth > $end) {
            if ($reader->nodeType === XMLReader::ELEMENT || $reader->nodeType === XMLReader::END_ELEMENT) {
                $opens = $reader->nodeType === XMLReader::ELEMENT && !$reader->isEmptyElement;
                if ($reader->localName === 't') {
                    $inText = $opens;
                } elseif ($reader->localName === 'rPh') {
                    $inPhonetic = $opens;
                }
            } elseif ($inText && !$inPhonetic) {
                $text .= $reader->value;
            }
        }
        return $text;
    }

    private function readFormats(): void
    {
        $custom = [];
        $inCellStyles = false;
        $reader = $this->part('xl/styles.xml', false);
        while ($reader?->read()) {
            if ($reader->localName === 'cellXfs') {
                $inCellStyles = $reader->nodeType === XMLReader::ELEMENT;
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'numFmt') {
                $custom[(int) $reader->getAttribute('numFmtId')] = (string) $reader->getAttribute('formatCode');
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'xf' && $inCellStyles) {
                $id = (int) $reader->getAttribute('numFmtId');
                $this->formats[] = $custom[$id] ?? Sheet::builtInFormat($id);
            }
        }
    }

    /** @return \Generator<int, list<mixed>> */
    private function readSheet(string $name): \Generator
    {
        $reader = $this->part($name);
        $row = 0;
        $cells = [];
        while ($reader->read()) {
            if ($reader->localName === 'row') {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $row = (int) ($reader->getAttribute('r') ?? $row + 1);
                    $cells = [];
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $cells) {
                    yield $row => array_replace(array_fill(0, max(array_keys($cells)) + 1, null), $cells);
                }
            } elseif ($reader->localName === 'c' && $reader->nodeType === XMLReader::ELEMENT) {
                $column = self::columnIndex($reader->getAttribute('r')) ?? ($cells ? max(array_keys($cells)) + 1 : 0);
                if ($column < self::MAX_COLUMNS) {
                    $cells[$column] = $this->cell($reader);
                }
            }
        }
    }

    /** "C7" is 2. */
    private static function columnIndex(?string $reference): ?int
    {
        if ($reference === null || !preg_match('/^([A-Z]{1,3})[0-9]+$/D', $reference, $part)) {
            return null;
        }
        $index = 0;
        foreach (str_split($part[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }
        return $index - 1;
    }

    private function cell(XMLReader $reader): mixed
    {
        $type = $reader->getAttribute('t') ?? 'n';
        $format = $this->formats[(int) $reader->getAttribute('s')] ?? 'general';
        if ($reader->isEmptyElement) {
            return null;
        }
        $value = null;
        $end = $reader->depth;
        $inValue = false;
        while ($reader->read() && $reader->depth > $end) {
            if ($reader->localName === 'is' && $reader->nodeType === XMLReader::ELEMENT) {
                $value = self::text($reader);
            } elseif ($reader->localName === 'v') {
                $inValue = $reader->nodeType === XMLReader::ELEMENT && !$reader->isEmptyElement;
            } elseif ($inValue) {
                $value .= $reader->value;
            }
        }
        if ($value === null) {
            return null;
        }
        return match ($type) {
            's' => Validation::squash($this->strings[(int) $value] ?? ''),
            'str', 'inlineStr', 'e' => Validation::squash($value),
            'b' => $value === '1',
            'd' => new \DateTimeImmutable($value),
            default => is_numeric($value)
                ? Sheet::number($value + 0, $format, $this->since1904) : Validation::squash($value),
        };
    }
}
