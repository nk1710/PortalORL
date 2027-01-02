<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Units;
use MedCare\ValidationError;

/** Bills: batch selection by expiry date, GST, totals and saving. */
final class Billing
{
    public const CREDIT = 'CREDIT';
    public const PAYMENT_MODES = [...Payments::MODES, self::CREDIT];
    /** Empty: sale without a hospital visit. */
    public const BILL_TYPES = ['OPD', 'IPD', 'Day Care', ''];
    /** A bill can be dated back for a sale that was not entered on its day. */
    public const MAX_DAYS_BACK = 30;

    /**
     * Chooses batches by earliest expiry date, skipping expired ones.
     *
     * Whole packs never come from opened packs. Loose tablets come from opened packs
     * first, and then from packs that are opened for this bill.
     *
     * @param int $packUnits tablets in a pack; only used when $loose is not 0
     * @return list<array{array, int, int}> batches with the packs and tablets taken from each
     */
    private static function selectBatches(Db $db, array $product, int $packs, int $loose, int $packUnits): array
    {
        $name = $product['name'];
        if (!$product['active']) {
            throw new ValidationError("$name is inactive and cannot be sold.");
        }
        $usable = [];
        $hasStock = false;
        $undated = $undatedLoose = $available = $availableLoose = 0;
        foreach (Stock::batchesOf($db, $product['id']) as $batch) {
            if (!$batch['quantity_on_hand'] && !$batch['loose_quantity']) {
                continue;
            }
            $hasStock = true;
            if (!$batch['expiry_date']) {
                $undated += $batch['quantity_on_hand'];
                $undatedLoose += $batch['loose_quantity'];
            } elseif ($batch['expiry_date'] >= Clock::today()) {
                $usable[] = $batch;
                $available += $batch['quantity_on_hand'];
                $availableLoose += $batch['loose_quantity'];
            }
        }
        if ($hasStock && !$usable && !$undated && !$undatedLoose) {
            throw new ValidationError("$name: only expired batches are left.");
        }
        if ($packs > $available || $loose > ($available - $packs) * $packUnits + $availableLoose) {
            throw new ValidationError("$name: " . Units::stockText($packs, $loose) . ' requested, but only '
                . Units::stockText($available, $availableLoose) . ' in stock.'
                . ($undated || $undatedLoose ? ' ' . Units::stockText($undated, $undatedLoose)
                    . ' more have no expiry date; an admin must fill it in first.' : ''));
        }
        $selected = [];
        foreach ($usable as $batch) {
            $takenPacks = min($packs, $batch['quantity_on_hand']);
            $packs -= $takenPacks;
            $selected[] = [$batch, $takenPacks, 0];
        }
        foreach ($selected as $index => [$batch, $takenPacks]) {
            $taken = min($loose, $batch['loose_quantity'] + ($batch['quantity_on_hand'] - $takenPacks) * $packUnits);
            $loose -= $taken;
            $selected[$index][2] = $taken;
        }
        return array_values(array_filter($selected, static fn (array $item): bool => $item[1] || $item[2]));
    }

    /** What the customer pays for an item before the discount. */
    public static function gross(array $item): int
    {
        return Units::share($item['rate'], $item['quantity'], $item['pack_units']);
    }

    /** Adds what is shown for saved bill items: prices per tablet for loose ones. */
    public static function withLabels(array $items): array
    {
        return array_map(static fn (array $item): array => $item + [
            'label' => $item['product_name'] . ($item['pack_units'] > 1 ? ' (loose)' : ''),
            'shown_mrp' => Units::share($item['mrp'], 1, $item['pack_units']),
            'shown_rate' => Units::share($item['rate'], 1, $item['pack_units']),
            'gross' => self::gross($item),
        ], $items);
    }

    /**
     * Calculates a bill without saving it.
     *
     * @param list<array{product_id: int, quantity?: int, loose?: int, units_per_pack?: ?int}> $lines
     *     quantity counts whole packs and loose counts tablets. units_per_pack is the answer of
     *     the user, used only while the medicine has no number yet.
     * @param array{amount?: int, rate?: int} $discount paise, or hundredths of a percent
     */
    public static function draft(Db $db, array $lines, array $discount): array
    {
        if (!$lines) {
            throw new ValidationError('Please add at least one medicine.');
        }
        $wanted = [];
        foreach ($lines as $line) {
            $sum = $wanted[$line['product_id']] ?? ['packs' => 0, 'loose' => 0, 'units' => null];
            $wanted[$line['product_id']] = [
                'packs' => $sum['packs'] + ($line['quantity'] ?? 0),
                'loose' => $sum['loose'] + ($line['loose'] ?? 0),
                'units' => $sum['units'] ?? $line['units_per_pack'] ?? null,
            ];
        }
        $defaultGst = Settings::get($db, 'default_gst_rate');
        $items = $errors = $learned = [];
        $needsPrescription = false;
        foreach ($wanted as $productId => ['packs' => $packs, 'loose' => $loose, 'units' => $answer]) {
            $product = $db->row('SELECT p.*, COALESCE(s.requires_prescription, 0) AS requires_prescription '
                . 'FROM products p LEFT JOIN schedule_rules s ON s.schedule_type = p.schedule_type '
                . 'WHERE p.id = ?', [$productId]) ?? throw new NotFoundError('Medicine not found.');
            try {
                $packUnits = $product['units_per_pack'] ?? $answer;
                if ($answer !== null && $product['units_per_pack'] === null) {
                    Products::checkUnitsPerPack($product['name'], $answer);
                    $learned[$productId] = $answer;
                }
                if (!$packs && !$loose) {
                    throw new ValidationError("{$product['name']}: please enter strips or tablets.");
                }
                if ($loose && $packUnits === null) {
                    throw new ValidationError("{$product['name']}: how many tablets are in 1 strip? "
                        . 'Please fill it in to sell loose tablets.');
                }
                if ($loose && $packUnits === 1) {
                    throw new ValidationError("{$product['name']} is sold only as a whole pack.");
                }
                $selected = self::selectBatches($db, $product, $packs, $loose, $packUnits ?? 1);
            } catch (ValidationError $error) {
                array_push($errors, ...$error->errors);
                continue;
            }
            foreach ($selected as [$batch]) {
                if (!$batch['rate']) {
                    $errors[] = "{$product['name']} has no MRP or selling price yet. An admin must fill it in first.";
                    continue 2;
                }
            }
            $needsPrescription = $needsPrescription || $product['requires_prescription'];
            $looseUnit = preg_match('/cap/i', "{$product['unit']} {$product['pack_size']}") ? 'Capsule' : 'Tablet';
            foreach ($selected as [$batch, $takenPacks, $takenLoose]) {
                $item = [
                    'product_id' => $productId, 'product_name' => $product['name'], 'batch_id' => $batch['id'],
                    'batch_no' => $batch['batch_no'], 'expiry_date' => $batch['expiry_date'],
                    'mrp' => $batch['list_mrp'], 'rate' => $batch['rate'],
                    'gst_rate' => $product['gst_rate'] ?? $defaultGst, 'hsn_code' => $product['hsn_code'],
                    'purchase_price' => $batch['purchase_price'],
                ];
                if ($takenPacks) {
                    $items[] = $item + ['quantity' => $takenPacks, 'pack_units' => 1, 'unit' => $product['unit']];
                }
                if ($takenLoose) {
                    $items[] = $item + ['quantity' => $takenLoose, 'pack_units' => $packUnits, 'unit' => $looseUnit];
                }
            }
        }
        if ($errors) {
            throw new ValidationError($errors);
        }

        $gross = array_map(self::gross(...), $items);
        $subtotal = array_sum($gross);
        $discountTotal = ($discount['amount'] ?? 0)
            + Units::divideHalfUp($subtotal * ($discount['rate'] ?? 0), Units::RATE_SCALE);
        if ($discountTotal > $subtotal) {
            throw new ValidationError('The discount must not be higher than the subtotal.');
        }
        foreach (Units::allocate($discountTotal, $gross) as $index => $share) {
            $amount = $gross[$index] - $share;
            [$taxable, $gst] = Units::splitGst($amount, $items[$index]['gst_rate']);
            $items[$index] += ['discount' => $share, 'taxable_amount' => $taxable, 'gst_amount' => $gst,
                'amount' => $amount];
        }
        $exact = $subtotal - $discountTotal;
        $total = Units::roundToRupee($exact);
        return [
            'items' => $items, 'subtotal' => $subtotal, 'discount' => $discountTotal,
            'gst_total' => array_sum(array_column($items, 'gst_amount')), 'round_off' => $total - $exact,
            'total' => $total, 'needs_prescription' => $needsPrescription,
            'learned_units' => $learned,
        ];
    }

    /** Indian financial year, April to March, such as "2026-27". */
    public static function financialYear(string $date): string
    {
        [$year, $month] = array_map('intval', explode('-', $date));
        $start = $month >= 4 ? $year : $year - 1;
        return sprintf('%d-%02d', $start, ($start + 1) % 100);
    }

    /** The earliest date that a bill can get now. Its number belongs to the financial year, so the date has to as well. */
    public static function earliestDate(): string
    {
        $today = Clock::today();
        return max(Clock::addDays($today, -self::MAX_DAYS_BACK), substr(self::financialYear($today), 0, 4) . '-04-01');
    }

    /** Consecutive numbers that restart every financial year. */
    private static function nextBillNo(Db $db): string
    {
        $prefix = self::financialYear(Clock::today()) . '/';
        $last = (int) $db->value('SELECT MAX(CAST(SUBSTR(bill_no, ?) AS INTEGER)) FROM bills WHERE bill_no LIKE ?',
            [strlen($prefix) + 1, "$prefix%"]);
        return $prefix . sprintf('%05d', $last + 1);
    }

    /**
     * Saves the bill, its items, the customer and the stock movements together.
     *
     * expected_total is the total the user saw. Saving the same request_token again
     * returns the bill that already exists.
     *
     * @param array $bill lines, discount, expected_total, request_token, payment_mode, bill_type,
     *     patient_no, doctor_name, prescription_ref, and customer: an id, the data of a new
     *     customer, or null
     */
    public static function save(Db $db, Actor $actor, array $bill): int
    {
        if (!in_array($bill['payment_mode'], self::PAYMENT_MODES, true)) {
            throw new ValidationError('Payment mode is not valid.');
        }
        if (!in_array($bill['bill_type'], self::BILL_TYPES, true)) {
            throw new ValidationError('Bill type is not valid.');
        }
        if ($bill['patient_no'] !== '' && $bill['bill_type'] === '') {
            throw new ValidationError('Please choose OPD, IPD or Day Care for the patient ID.');
        }
        if ($bill['payment_mode'] === self::CREDIT && $bill['customer'] === null) {
            throw new ValidationError('A credit bill needs a customer.');
        }
        return $db->transaction(static function () use ($db, $actor, $bill): int {
            $existing = $db->value('SELECT id FROM bills WHERE request_token = ?', [$bill['request_token']]);
            if ($existing !== null) {
                return $existing;
            }
            $draft = self::draft($db, $bill['lines'], $bill['discount']);
            if ($draft['total'] !== $bill['expected_total']) {
                throw new ValidationError('Prices changed meanwhile. Please check the new total.');
            }
            if ($draft['needs_prescription'] && ($bill['doctor_name'] === '' || $bill['prescription_ref'] === '')) {
                throw new ValidationError('Doctor name and prescription reference are required, because '
                    . 'this bill contains a scheduled drug.');
            }
            $customer = $bill['customer'];
            $customerId = match (true) {
                is_array($customer) => Customers::create($db, ...$customer),
                is_int($customer) => Customers::get($db, $customer)['id'],
                default => null,
            };
            $billNo = self::nextBillNo($db);
            $billId = $db->insert('bills', [
                'bill_no' => $billNo, 'request_token' => $bill['request_token'], 'customer_id' => $customerId,
                'bill_date' => Clock::timestamp(), 'bill_type' => $bill['bill_type'],
                'patient_no' => $bill['patient_no'], 'subtotal' => $draft['subtotal'],
                'discount' => $draft['discount'], 'gst_total' => $draft['gst_total'],
                'round_off' => $draft['round_off'], 'total' => $draft['total'],
                'payment_mode' => $bill['payment_mode'], 'doctor_name' => $bill['doctor_name'],
                'prescription_ref' => $bill['prescription_ref'], 'created_by' => $actor->id,
            ]);
            if ($bill['payment_mode'] !== self::CREDIT && $draft['total']) {
                Payments::receive($db, $actor, $billId, $draft['total'], $bill['payment_mode']);
            }
            foreach ($draft['learned_units'] as $productId => $units) {
                Products::learnUnitsPerPack($db, $actor, $productId, $units);
            }
            foreach ($draft['items'] as $item) {
                $db->insert('bill_items', ['bill_id' => $billId]
                    + array_diff_key($item, ['product_id' => 1, 'batch_no' => 1, 'expiry_date' => 1]));
                if ($item['pack_units'] > 1) {
                    Stock::sellLoose($db, $actor, $item['batch_id'], $item['quantity'], $item['pack_units'],
                        "Bill $billNo ({$item['quantity']} loose)");
                } else {
                    Stock::move($db, $actor, $item['batch_id'], 'SALE', -$item['quantity'], "Bill $billNo");
                }
            }
            return $billId;
        });
    }

    public static function get(Db $db, int $id): array
    {
        return $db->row('SELECT b.*, c.name AS customer_name, c.phone AS customer_phone, u.username, u.role '
            . 'FROM bills b LEFT JOIN customers c ON c.id = b.customer_id '
            . 'JOIN users u ON u.id = b.created_by WHERE b.id = ?', [$id])
            ?? throw new NotFoundError('Bill not found.');
    }

    public static function items(Db $db, int $billId): array
    {
        return self::withLabels($db->all('SELECT i.*, t.batch_no, t.expiry_date FROM bill_items i '
            . 'JOIN batches t ON t.id = i.batch_id WHERE i.bill_id = ? ORDER BY i.id', [$billId]));
    }

    /** Taxable amount, CGST and SGST per GST rate. */
    public static function gstBreakup(array $items): array
    {
        $rates = [];
        foreach ($items as $item) {
            $rates[$item['gst_rate']] ??= ['taxable' => 0, 'gst' => 0];
            $rates[$item['gst_rate']]['taxable'] += $item['taxable_amount'];
            $rates[$item['gst_rate']]['gst'] += $item['gst_amount'];
        }
        ksort($rates);
        $result = [];
        foreach ($rates as $rate => $sum) {
            $cgst = intdiv($sum['gst'], 2);
            $result[] = ['rate' => $rate, 'taxable' => $sum['taxable'], 'cgst' => $cgst,
                'sgst' => $sum['gst'] - $cgst];
        }
        return $result;
    }

    /** Returns SQL and parameters for the list of bills. */
    public static function search(string $text = '', ?int $customerId = null, bool $dueOnly = false): array
    {
        $sql = 'SELECT b.*, c.name AS customer_name, c.phone AS customer_phone, a.due FROM bills b '
            . 'JOIN bill_balances a ON a.bill_id = b.id '
            . 'LEFT JOIN customers c ON c.id = b.customer_id WHERE 1 = 1';
        $params = [];
        if ($dueOnly) {
            $sql .= ' AND a.due > 0';
        }
        if ($customerId !== null) {
            $sql .= ' AND b.customer_id = ?';
            $params = [$customerId];
        } elseif ($text !== '') {
            $sql .= " AND (b.bill_no LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\')";
            $params = array_fill(0, 3, Db::like($text));
        }
        return ["$sql ORDER BY b.id DESC", $params];
    }
}
