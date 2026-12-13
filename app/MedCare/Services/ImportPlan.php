<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Clock;
use MedCare\Db;
use MedCare\Spreadsheet\Sheet;
use MedCare\Units;
use MedCare\ValidationError;

/**
 * Excel import, second half: works out what every row of the file will do.
 *
 * Only the medicine name is required. A blank cell never overwrites anything: it
 * stays empty for a new medicine and changes nothing for an existing one.
 *
 * A planned row is an array with the keys of BLANK_ROW. "parsed" holds the values of
 * the row itself, "product" the medicine as it will be after the import.
 */
final class ImportPlan
{
    private const NO_BATCH = 'NOBATCH';
    public const PRICE_KEYS = ['mrp', 'selling_price'];
    private const BLANK_ROW = [
        'row_number' => 0, 'parsed' => [], 'product' => [], 'product_id' => null, 'is_new_product' => false,
        'old' => [], 'new' => [], // changes of the medicine
        'keeps_batch_prices' => false, // other batches stay at the old price
        'batch_no' => '', 'batch_id' => null, 'adds_batch' => false,
        'batch_prices' => null, // own prices of the batch, if the row has any
        'batch_old' => [], 'batch_new' => [], 'warnings' => [], 'blanks' => [],
    ];

    /** @var list<array> planned rows */
    public array $rows = [];
    /** @var list<array{row_number: int, name: string, reasons: list<string>}> */
    public array $errors = [];

    /** @var list<array> medicines of the database and of the file, with their rows of the file */
    private array $medicines = [];
    /** @var array<string, list<int>> name in lower case => positions in $medicines */
    private array $byName = [];

    /** Validates every row and works out what the import would do. */
    public static function build(Db $db, Sheet $sheet, array $mapping, array $basis): self
    {
        ImportRows::checkMapping($mapping, $sheet->headers);
        $plan = new self();
        $plan->loadMedicines($db);
        $parser = new ImportRows($db, $mapping, $basis);
        foreach ($sheet->rows as $number => $cells) {
            [$values, $errors, $warnings] = $parser->parse($cells);
            $row = ['row_number' => $number, 'values' => $values, 'warnings' => $warnings];
            $medicine = $errors ? null : $plan->findOrAdd($values, $errors);
            if ($medicine === null) {
                $plan->reject($row, ...$errors);
            } else {
                $plan->medicines[$medicine]['rows'][] = $row;
            }
        }
        foreach ($plan->medicines as $medicine) {
            if ($medicine['rows']) {
                $plan->planMedicine($medicine);
            }
        }
        $byNumber = static fn (array $a, array $b): int => $a['row_number'] <=> $b['row_number'];
        usort($plan->rows, $byNumber);
        usort($plan->errors, $byNumber);
        return $plan;
    }

    public static function action(array $row): string
    {
        if ($row['is_new_product']) {
            return 'Create';
        }
        return $row['new'] || $row['adds_batch'] || $row['batch_new'] ? 'Update' : 'No change';
    }

    public function count(string $action): int
    {
        return count(array_filter($this->rows, static fn (array $row): bool => self::action($row) === $action));
    }

    /** Rows that somebody should look at before the import. */
    public function toCheck(): array
    {
        return array_values(array_filter($this->rows,
            static fn (array $row): bool => $row['warnings'] || $row['blanks']));
    }

    /** Fingerprint that changes whenever the result of the import would change. */
    public function digest(): string
    {
        return hash('sha256', json_encode($this->rows, JSON_THROW_ON_ERROR));
    }

    /** Text for the preview and the audit log. Unknown values are empty. */
    public static function readable(array $values): array
    {
        return array_map(static fn (mixed $value): mixed => $value ?? '', Products::readable($values));
    }

    /** Changes of a row as lines of text for the preview. */
    public static function describe(array $row): array
    {
        $lines = [];
        $number = $row['batch_no'];
        // A batch without its own MRP and selling price has those of the medicine.
        $shown = static fn (string $key, mixed $value): string => (string) ($value !== '' ? $value
            : (in_array($key, self::PRICE_KEYS, true) ? 'price of medicine' : '-'));
        if (!$row['is_new_product']) {
            $old = self::readable($row['old']);
            foreach (self::readable($row['new']) as $key => $value) {
                $lines[] = str_replace('_', ' ', $key) . ': ' . ($old[$key] === '' ? '-' : $old[$key]) . " → $value";
            }
        }
        if ($row['adds_batch']) {
            if (!$row['is_new_product']) {
                $lines[] = "new batch $number: " . ($row['parsed']['quantity'] ?? 0);
            }
            return $lines;
        }
        $old = self::readable($row['batch_old']);
        foreach (self::readable($row['batch_new']) as $key => $value) {
            $lines[] = str_replace('_', ' ', $key) . " of $number: " . $shown($key, $old[$key]) . ' → '
                . $shown($key, $value);
        }
        return $lines;
    }

    // --- Finding the medicine --------------------------------------------------

    private function loadMedicines(Db $db): void
    {
        $positions = [];
        foreach ($db->all('SELECT * FROM products') as $product) {
            $positions[$product['id']] = $this->remember($product['id'],
                array_replace(Products::BLANK, array_intersect_key($product, Products::BLANK)));
        }
        foreach ($db->all('SELECT * FROM batches') as $batch) {
            $this->medicines[$positions[$batch['product_id']]]['batches'][self::key($batch['batch_no'])] = $batch;
        }
    }

    /** Names are compared without regard to upper and lower case. The prefix keeps "12" a text. */
    private static function key(string $text): string
    {
        return '#' . mb_strtolower($text);
    }

    private function remember(?int $id, array $data): int
    {
        $this->medicines[] = ['id' => $id, 'data' => $data, 'batches' => [], 'rows' => []];
        $position = count($this->medicines) - 1;
        $this->byName[self::key($data['name'])][] = $position;
        return $position;
    }

    private function reject(array $row, string ...$reasons): void
    {
        $this->errors[] = ['row_number' => $row['row_number'], 'name' => $row['values']['name'],
            'reasons' => array_values($reasons)];
    }

    /** Finds the medicine by name, plus company and pack size when given. Returns its position. */
    private function findOrAdd(array $values, array &$errors): ?int
    {
        $matches = fn (int $position, bool $exact): bool => array_reduce(['company', 'pack_size'],
            fn (bool $all, string $key): bool => $all && ((!$exact && $values[$key] === '')
                || self::key($values[$key]) === self::key($this->medicines[$position]['data'][$key])), true);
        $candidates = array_filter($this->byName[self::key($values['name'])] ?? [],
            static fn (int $position): bool => $matches($position, false));
        if (count($candidates) > 1) {
            $candidates = array_filter($candidates, static fn (int $position): bool => $matches($position, true));
            if (!$candidates) {
                $errors[] = 'Several medicines have this name. Company and Pack Size are needed to tell them apart';
                return null;
            }
        }
        return $candidates ? reset($candidates) : $this->remember(null, [
            'name' => $values['name'], 'company' => $values['company'], 'pack_size' => $values['pack_size'],
        ] + Products::BLANK);
    }

    // --- Planning one medicine ---------------------------------------------------

    private function planMedicine(array $medicine): void
    {
        $accepted = [];
        foreach ($this->nameBatches($medicine) as [$row, $batchNo]) {
            $batch = $batchNo === '' ? null : $medicine['batches'][self::key($batchNo)] ?? null;
            $problem = self::problem($medicine, $row['values'], $batch, $batchNo);
            if ($problem !== '') {
                $this->reject($row, $problem);
            } else {
                $accepted[] = ['row' => $row, 'batch_no' => $batchNo, 'batch' => $batch];
            }
        }
        if (!$accepted) {
            return;
        }
        usort($accepted, static fn (array $a, array $b): int
            => $a['row']['row_number'] <=> $b['row']['row_number']);

        [$data, $priceRow] = self::merge($medicine, $accepted);
        [$old, $new] = Products::changes($medicine['data'], $data);
        foreach ($accepted as $position => ['row' => $row, 'batch_no' => $batchNo, 'batch' => $batch]) {
            $planned = ['row_number' => $row['row_number'], 'parsed' => $row['values'], 'product' => $data,
                'product_id' => $medicine['id'], 'batch_no' => $batchNo, 'warnings' => $row['warnings'],
            ] + self::BLANK_ROW;
            if ($position === 0) {
                $planned['is_new_product'] = $medicine['id'] === null;
                if ($medicine['id'] !== null) {
                    [$planned['old'], $planned['new']] = [$old, $new];
                    $planned['keeps_batch_prices'] = $priceRow !== null && self::batchName($priceRow) !== ''
                        && array_intersect_key($new, array_flip(self::PRICE_KEYS));
                }
            }
            if ($batchNo !== '') {
                self::planBatch($planned, $medicine, $batch);
            }
            self::note($planned, $medicine);
            $this->rows[] = $planned;
        }
    }

    /** Rows with the same name describe the same batch. Empty: the row is about no batch. */
    private static function batchName(array $values): string
    {
        if ($values['batch_no'] !== '') {
            return $values['batch_no'];
        }
        if ($values['quantity'] === null && !$values['loose_quantity']) {
            return '';
        }
        return self::NO_BATCH . ($values['expiry_date'] ? '-' . str_replace('-', '', $values['expiry_date']) : '');
    }

    /**
     * Gives every row its batch number.
     *
     * Stock lists can hold the same batch number several times, for example from
     * two vendors. The further ones get a number such as "B12 (2)".
     *
     * @return list<array{array, string}>
     */
    private function nameBatches(array $medicine): array
    {
        $groups = [];
        foreach ($medicine['rows'] as $row) {
            $groups[self::key(self::batchName($row['values']))][] = $row;
        }
        $result = [];
        foreach ($groups as $rows) {
            $base = self::batchName($rows[0]['values']);
            $unique = [];
            foreach ($rows as $row) {
                // Rows about no batch describe only the medicine, so one of them is enough.
                $content = $base === '' ? '' : mb_strtolower(json_encode($row['values'],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if (isset($unique[$content])) {
                    $this->reject($row, "Duplicate of row {$unique[$content]['row_number']}");
                } else {
                    $unique[$content] = $row;
                }
            }
            $rows = array_values($unique);
            if ($base === '') {
                $result[] = [$rows[0], ''];
                continue;
            }
            if (str_starts_with($base, self::NO_BATCH . '-') && !isset($medicine['batches'][self::key($base)])) {
                // Stock that was imported before its expiry date was known.
                $undated = $medicine['batches'][self::key(self::NO_BATCH)] ?? null;
                if ($undated && in_array($undated['expiry_date'], [null, $rows[0]['values']['expiry_date']], true)) {
                    $base = self::NO_BATCH;
                }
            }
            array_push($result, ...self::numberBatches($medicine, $base, $rows));
        }
        return $result;
    }

    private static function numberBatches(array $medicine, string $base, array $rows): array
    {
        $names = [$base];
        while (count($names) < count($rows)
                || isset($medicine['batches'][self::key("$base (" . (count($names) + 1) . ')')])) {
            $names[] = "$base (" . (count($names) + 1) . ')';
        }
        usort($rows, static fn (array $a, array $b): int
            => (int) ImportRows::hasStock($b['values']) <=> (int) ImportRows::hasStock($a['values']));
        $result = $waiting = [];
        // Batches of an earlier import are recognised by expiry date and vendor.
        foreach ($rows as $row) {
            foreach ($names as $index => $name) {
                $batch = $medicine['batches'][self::key($name)] ?? null;
                if ($batch && $batch['expiry_date'] === $row['values']['expiry_date']
                        && self::key($batch['vendor']) === self::key($row['values']['vendor'])) {
                    unset($names[$index]);
                    $result[] = [$row, $name];
                    continue 2;
                }
            }
            $waiting[] = $row;
        }
        foreach ($waiting as $row) {
            $name = array_shift($names);
            if ($name !== $base && ImportRows::hasStock($row['values'])) {
                $row['warnings'][] = "Batch number $base is in the file more than once. This row is kept as $name.";
            }
            $result[] = [$row, $name];
        }
        return $result;
    }

    private static function problem(array $medicine, array $values, ?array $batch, string $batchNo): string
    {
        if (mb_strlen($batchNo) > Stock::MAX_BATCH_NO_LENGTH) {
            return 'Batch No is too long';
        }
        if ($batch && $batch['expiry_date'] && $values['expiry_date']
                && $batch['expiry_date'] !== $values['expiry_date']) {
            return "Batch $batchNo already exists with expiry date " . Clock::displayDate($batch['expiry_date']);
        }
        ['mrp' => $mrp, 'selling_price' => $selling] = $medicine['data'];
        if ($batchNo === '' && $values['mrp'] && !$values['selling_price'] && (int) $selling > $values['mrp']) {
            return 'The current Selling Price ' . Units::rupees($selling) . ' is higher than the new MRP';
        }
        if ($batchNo === '' && $values['selling_price'] && !$values['mrp'] && $mrp
                && $values['selling_price'] > $mrp) {
            return 'Selling Price is higher than the current MRP ' . Units::rupees($mrp);
        }
        return '';
    }

    /** MRP and selling price that apply to a batch now. */
    private static function currentPrices(array $medicine, ?array $batch): array
    {
        $source = $batch && ($batch['mrp'] || $batch['selling_price']) ? $batch : $medicine['data'];
        return [$source['mrp'], $source['selling_price']];
    }

    /** Fills a blank price from the current one, unless the two do not fit together. */
    private static function combinePrices(array $values, array $current): array
    {
        [$mrp, $selling] = [$values['mrp'] ?: $current[0], $values['selling_price'] ?: $current[1]];
        return $mrp && $selling && $selling > $mrp ? [$values['mrp'], $values['selling_price']] : [$mrp, $selling];
    }

    /**
     * Combines the rows with the current medicine.
     *
     * When rows differ, the batch with the latest expiry date decides, because
     * it is the newest stock. The other batches keep their own prices.
     *
     * @return array{array, ?array} the medicine, and the values of the row that set its price
     */
    private static function merge(array $medicine, array $accepted): array
    {
        usort($accepted, static fn (array $a, array $b): int
            => [$b['row']['values']['expiry_date'] ?? '', $b['row']['row_number']]
                <=> [$a['row']['values']['expiry_date'] ?? '', $a['row']['row_number']]);
        $data = $medicine['data'];
        foreach (['purchase_price', 'gst_rate', 'schedule_type', 'hsn_code', 'unit'] as $key) {
            foreach ($accepted as $item) {
                if (!in_array($item['row']['values'][$key], [null, ''], true)) {
                    $data[$key] = $item['row']['values'][$key];
                    break;
                }
            }
        }
        foreach ($accepted as $item) {
            $values = $item['row']['values'];
            if ($values['mrp'] || $values['selling_price']) {
                [$data['mrp'], $data['selling_price']] = self::combinePrices($values,
                    self::currentPrices($medicine, $item['batch']));
                return [$data, $values];
            }
        }
        return [$data, null];
    }

    private static function planBatch(array &$planned, array $medicine, ?array $batch): void
    {
        $values = $planned['parsed'];
        if ($batch === null && !ImportRows::hasStock($values)) {
            return; // an empty batch is not worth keeping
        }
        $wanted = [];
        if ($values['mrp'] || $values['selling_price']) {
            $prices = self::combinePrices($values, self::currentPrices($medicine, $batch));
            $followsMedicine = $prices === [$planned['product']['mrp'], $planned['product']['selling_price']];
            $planned['batch_prices'] = $followsMedicine ? [null, null] : $prices;
            $wanted = array_combine(self::PRICE_KEYS, $planned['batch_prices']);
        }
        if ($values['purchase_price']) {
            $wanted['purchase_price'] = $values['purchase_price'];
        }
        if ($values['quantity'] !== null) {
            $wanted['quantity'] = $values['quantity'];
            $wanted['loose_quantity'] = $values['loose_quantity'];
        }
        if ($batch === null) {
            $planned['adds_batch'] = true;
            $planned['batch_new'] = $wanted;
            return;
        }
        $planned['batch_id'] = $batch['id'];
        if ($values['expiry_date'] && !$batch['expiry_date']) {
            $wanted['expiry_date'] = $values['expiry_date'];
        }
        if ($values['vendor'] !== '' && $batch['vendor'] === '') {
            $wanted['vendor'] = $values['vendor'];
        }
        [$planned['batch_old'], $planned['batch_new']] = Products::changes(
            ['quantity' => $batch['quantity_on_hand']] + $batch, $wanted);
    }

    /** Adds warnings and the list of values that stay blank. */
    private static function note(array &$planned, array $medicine): void
    {
        [$values, $data] = [$planned['parsed'], $planned['product']];
        if ($values['gst_rate'] !== null && $values['gst_rate'] !== $data['gst_rate']) {
            $planned['warnings'][] = 'GST differs from another row of this medicine, which is used.';
        }
        if ($medicine['id'] === null || $planned['adds_batch']) {
            $keys = ['mrp', 'purchase_price', 'selling_price'];
            if ($data['gst_rate'] === null) {
                $keys[] = 'gst_rate';
            }
            if (ImportRows::hasStock($values)) {
                array_push($keys, 'batch_no', 'expiry_date');
            }
            foreach ($keys as $key) {
                if ($values[$key] === null || $values[$key] === '') {
                    $planned['blanks'][] = ImportRows::label($key);
                }
            }
        }
        if (!($values['mrp'] || $values['selling_price'] || $data['mrp'] || $data['selling_price'])) {
            $planned['warnings'][] = 'No MRP or selling price: cannot be sold until it is filled in.';
        }
    }
}
