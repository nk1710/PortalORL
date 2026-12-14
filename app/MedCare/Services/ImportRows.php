<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Spreadsheet\Sheet;
use MedCare\Units;
use MedCare\Validation;
use MedCare\ValidationError;

/**
 * Excel import, first half: column names, mapping and parsing of single rows.
 *
 * A parsed row is an array with the keys of BLANK_ROW. Null or an empty text means
 * that the cell is blank. A basis is ['sale' => bool, 'purchase' => bool] and tells
 * whether the prices in the file are without GST. The app stores them with GST.
 */
final class ImportRows
{
    /** key => [label, names used in files] */
    public const FIELDS = [
        'name' => ['Medicine Name', ['medicinename', 'name', 'medicine', 'product', 'productname', 'item', 'itemname',
            'drugname', 'particulars', 'description', 'itemsdescription']],
        'company' => ['Company', ['company', 'companyname', 'manufacturer', 'mfg', 'mfr', 'brand', 'make']],
        'pack_size' => ['Pack Size', ['packsize', 'pack', 'packing', 'packaging']],
        'unit' => ['Unit (UOM)', ['unit', 'uom', 'uqc', 'formulation', 'form', 'dosageform']],
        'hsn_code' => ['HSN', ['hsn', 'hsncode', 'hsnsac']],
        'mrp' => ['MRP', ['mrp', 'maxretailprice', 'maximumretailprice', 'mrprs', 'mrpinr']],
        'purchase_price' => ['Purchase Price', ['purchaseprice', 'costprice', 'cost', 'ptr', 'purchaserate', 'cp',
            'buyingprice', 'prate', 'pprice', 'purchaseraters', 'purchasepricers']],
        'selling_price' => ['Selling Price', ['sellingprice', 'saleprice', 'sellprice', 'sp', 'salerate',
            'sellingrate', 'srate', 'saleraters', 'sellingpricers']],
        'gst_rate' => ['GST %', ['gst', 'gstrate', 'gstpercent', 'tax', 'taxrate']],
        'schedule_type' => ['Schedule', ['schedule', 'scheduletype', 'sch']],
        'quantity' => ['Quantity', ['quantity', 'qty', 'stock', 'stockqty', 'closingstock', 'currentstock',
            'balance']],
        'batch_no' => ['Batch No', ['batchno', 'batch', 'batchnumber', 'lot', 'lotno', 'bno']],
        'expiry_date' => ['Expiry Date', ['expirydate', 'expiry', 'exp', 'expdate', 'expires', 'validupto']],
        'vendor' => ['Vendor', ['vendor', 'vendorname', 'supplier', 'suppliername']],
    ];
    public const REQUIRED = 'name';
    private const BLANK_ROW = [
        'name' => '', 'company' => '', 'pack_size' => '', 'unit' => '', 'hsn_code' => '', 'mrp' => null,
        'purchase_price' => null, 'selling_price' => null, 'gst_rate' => null, 'schedule_type' => null,
        'quantity' => null, 'loose_quantity' => 0, 'batch_no' => '', 'expiry_date' => null, 'vendor' => '',
    ];
    private const TEXT_LIMITS = ['name' => 200, 'company' => 200, 'pack_size' => 50, 'unit' => 20, 'vendor' => 200,
        'batch_no' => Stock::MAX_BATCH_NO_LENGTH];
    /** Written in many lists where a value is missing. */
    private const BLANK_MARKS = ['', '-', '--', 'na', 'n/a', 'nil', 'none', 'null'];
    /** "90183990 (2.5%+2.5%)": HSN code with both halves of the GST rate. */
    private const HSN_WITH_GST = '/^(.*?)\(\s*([0-9.]*)\s*%?\s*\+\s*([0-9.]*)\s*%?\s*\)$/uD';
    /** "13 + {3}": 13 full packs and 3 loose units. */
    private const PACKS_AND_LOOSE = '/^([0-9]+)\s*\+\s*\{?\s*([0-9]{1,6})\s*\}?$/uD';
    /** Paise by which a price can be off because it was rounded in the file. */
    private const ROUNDING = 3;

    private int $defaultGst;
    /** @var array<string, string|null|BadValue> */
    private array $schedules = [];

    public function __construct(private Db $db, private array $mapping,
                                private array $basis = ['sale' => false, 'purchase' => false])
    {
        $this->defaultGst = Settings::get($db, 'default_gst_rate');
    }

    public static function label(string $key): string
    {
        return self::FIELDS[$key][0];
    }

    public static function readFile(string $file): Sheet
    {
        return Sheet::read($file, array_merge(...array_column(self::FIELDS, 1)));
    }

    public static function hasStock(array $row): bool
    {
        return $row['quantity'] || $row['loose_quantity'];
    }

    // --- Column mapping ------------------------------------------------------

    /** Maps fields to column numbers from the last import, then from common names. */
    public static function suggestMapping(array $headers, array $saved): array
    {
        $simplified = array_map(Sheet::simplify(...), $headers);
        $mapping = [];
        foreach (self::FIELDS as $key => $field) {
            $column = isset($saved[$key]) ? array_search($saved[$key], $headers, true) : false;
            if ($column !== false) {
                $mapping[$key] = $column;
            }
        }
        foreach (self::FIELDS as $key => [, $synonyms]) {
            foreach (isset($mapping[$key]) ? [] : $synonyms as $synonym) {
                $column = array_search($synonym, $simplified, true);
                if ($column !== false && !in_array($column, $mapping, true)) {
                    $mapping[$key] = $column;
                    break;
                }
            }
        }
        return $mapping;
    }

    public static function checkMapping(array $mapping, array $headers): void
    {
        $errors = isset($mapping[self::REQUIRED]) ? []
            : ['Please choose a column for ' . self::label(self::REQUIRED) . '.'];
        $fields = [];
        foreach (array_keys(self::FIELDS) as $key) {
            if (isset($mapping[$key])) {
                $fields[$mapping[$key]][] = self::label($key);
            }
        }
        ksort($fields);
        foreach ($fields as $column => $labels) {
            if (!isset($headers[$column])) {
                $errors[] = 'The column mapping is not valid.';
            } elseif (count($labels) > 1) {
                $errors[] = "The column \"$headers[$column]\" is chosen for " . implode(' and ', $labels)
                    . '. Keep it for one of them and set the other to "Not in file".';
            }
        }
        if ($errors) {
            throw new ValidationError($errors);
        }
    }

    /** Remembers the mapping by header text, so the next upload can reuse it. */
    public static function saveMapping(Db $db, array $mapping, array $headers): void
    {
        Settings::save($db, 'excel_mapping',
            array_map(static fn (int $column): string => $headers[$column], $mapping));
    }

    // --- Parsing ---------------------------------------------------------------

    /** Cells by field. Blank ones are left out. */
    private function rawValues(array $cells): array
    {
        $values = [];
        foreach ($this->mapping as $key => $column) {
            $value = $cells[$column] ?? null;
            if ($value !== null
                    && !in_array(strtolower(trim(Validation::string($value))), self::BLANK_MARKS, true)) {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    /**
     * Parses every cell on its own and collects all problems of the row.
     *
     * @return array{array, list<string>, list<string>} row, errors and warnings
     */
    public function parse(array $cells): array
    {
        $raw = $this->rawValues($cells);
        $row = self::BLANK_ROW;
        $errors = $warnings = [];
        foreach (self::TEXT_LIMITS as $key => $limit) {
            $row[$key] = Validation::trim(Validation::string($raw[$key] ?? ''));
            if (mb_strlen($row[$key]) > $limit) {
                $errors[] = self::label($key) . " must be at most $limit characters";
            }
        }
        if ($row['name'] === '') {
            $errors[] = 'Medicine Name is required';
        }

        $raw = self::splitCombinedCells($row, $raw);
        // Zero means that a price is not known.
        $price = static fn (mixed $value): ?int => Validation::money($value, true) ?: null;
        $parsers = [
            'mrp' => $price, 'purchase_price' => $price, 'selling_price' => $price,
            'gst_rate' => Validation::rate(...), 'quantity' => Validation::int(...),
            'expiry_date' => Validation::expiry(...), 'schedule_type' => $this->schedule(...),
        ];
        foreach ($parsers as $key => $parser) {
            if (isset($raw[$key])) {
                try {
                    $row[$key] = $parser($raw[$key]);
                } catch (BadValue $error) {
                    $errors[] = self::label($key) . ' ' . $error->getMessage();
                }
            }
        }
        if (isset($raw['hsn_code'])) {
            try {
                $row['hsn_code'] = Validation::hsn($raw['hsn_code']);
            } catch (BadValue $error) {
                $warnings[] = 'HSN ' . Validation::string($raw['hsn_code'])
                    . " {$error->getMessage()}. It is left blank.";
            }
        }
        if ($row['selling_price'] && $row['mrp'] && $row['selling_price'] > $row['mrp']) {
            $errors[] = 'Selling Price is higher than MRP';
        }
        if (!$errors) {
            $this->includeGst($row);
            array_push($warnings, ...self::warnings($row));
        }
        return [$row, $errors, $warnings];
    }

    private static function splitCombinedCells(array &$row, array $raw): array
    {
        $hsn = Validation::trim(Validation::string($raw['hsn_code'] ?? ''));
        if (preg_match(self::HSN_WITH_GST, $hsn, $part)) {
            $raw['hsn_code'] = Validation::trim($part[1]);
            if ($raw['hsn_code'] === '') {
                unset($raw['hsn_code']);
            }
            if ($part[2] !== '' && $part[3] !== '' && !isset($raw['gst_rate'])) {
                try {
                    $raw['gst_rate'] = Units::rupees(Validation::rate($part[2]) + Validation::rate($part[3]));
                } catch (BadValue) {
                    $raw['gst_rate'] = "$part[2]+$part[3]"; // reported like any wrong rate
                }
            }
        }
        $packs = Validation::trim(Validation::string($raw['quantity'] ?? ''));
        if (preg_match(self::PACKS_AND_LOOSE, $packs, $part)) {
            $raw['quantity'] = $part[1];
            $row['loose_quantity'] = (int) $part[2];
        }
        return $raw;
    }

    /** The same few values repeat in thousands of rows, so the results are kept. */
    private function schedule(mixed $value): ?string
    {
        $key = Validation::string($value);
        if (!array_key_exists($key, $this->schedules)) {
            try {
                $this->schedules[$key] = Schedules::normalise($this->db, $key);
            } catch (BadValue $error) {
                $this->schedules[$key] = $error;
            }
        }
        $result = $this->schedules[$key];
        return $result instanceof BadValue ? throw $result : $result;
    }

    private function includeGst(array &$row): void
    {
        $rate = $row['gst_rate'] ?? $this->defaultGst;
        if ($this->basis['sale'] && $row['selling_price']) {
            $row['selling_price'] = Units::addGst($row['selling_price'], $rate);
            // MRP / 1.05 was rounded in the file, so it may not lead back to the MRP exactly.
            if ($row['mrp'] && $row['selling_price'] > $row['mrp'] - self::ROUNDING) {
                $row['selling_price'] = $row['mrp'];
            }
        }
        if ($this->basis['purchase'] && $row['purchase_price']) {
            $row['purchase_price'] = Units::addGst($row['purchase_price'], $rate);
        }
    }

    private static function warnings(array $row): array
    {
        $warnings = [];
        $price = $row['selling_price'] ?? $row['mrp'];
        if ($price && $row['purchase_price']) {
            $units = preg_match('/^[0-9]{1,4}/', $row['pack_size'], $part) ? (int) $part[0] : 1;
            if ($price < $row['purchase_price']) {
                $warnings[] = 'Selling price is below purchase price.';
            } elseif ($units > 1 && $row['purchase_price'] * $units <= $price) {
                $warnings[] = 'Purchase price is very low. Please check that it is for '
                    . "the whole pack of $units, not for one unit.";
            }
        }
        if (self::hasStock($row) && !$row['expiry_date']) {
            $warnings[] = 'No expiry date: cannot be sold until it is filled in.';
        }
        if (self::hasStock($row) && $row['expiry_date'] && $row['expiry_date'] < Clock::today()) {
            $warnings[] = 'Already expired: added as expired stock, which cannot be sold.';
        }
        if ($row['loose_quantity']) {
            $warnings[] = "{$row['loose_quantity']} loose units: they can be sold "
                . 'once the number of tablets per strip is filled in.';
        }
        return $warnings;
    }

    /**
     * Finds out whether the prices are without GST.
     *
     * In such files the sale rate plus GST gives the MRP in most rows. Purchase
     * rates of the same file are then taken to be without GST too.
     */
    public static function suggestBasis(Db $db, Sheet $sheet, array $mapping): array
    {
        $compared = $matching = 0;
        if (isset($mapping['mrp'], $mapping['selling_price'])) {
            $parser = new self($db, $mapping);
            foreach ($sheet->rows as $cells) {
                [$row, $errors] = $parser->parse($cells);
                if (!$errors && $row['mrp'] && $row['selling_price'] && $row['gst_rate']) {
                    $compared++;
                    $difference = abs(Units::addGst($row['selling_price'], $row['gst_rate']) - $row['mrp']);
                    $matching += (int) ($row['selling_price'] < $row['mrp'] && $difference <= self::ROUNDING);
                }
            }
        }
        $withoutGst = $matching * 2 > $compared;
        return ['sale' => $withoutGst, 'purchase' => $withoutGst];
    }
}
