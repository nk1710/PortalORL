<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Units;
use MedCare\ValidationError;

/**
 * Medicines: search, create and edit.
 *
 * The data of a medicine is an array with the keys of BLANK. Null means "not known yet".
 */
final class Products
{
    public const BLANK = [
        'name' => '', 'company' => '', 'pack_size' => '', 'mrp' => null, 'purchase_price' => null,
        'selling_price' => null, 'gst_rate' => null, 'schedule_type' => null, 'reorder_level' => null,
        'hsn_code' => '', 'unit' => 'Unit', 'units_per_pack' => null, 'active' => 1,
    ];
    public const MAX_UNITS_PER_PACK = 1000;
    private const EXPIRING_DAYS = 30;
    private const PROTECTED = ['mrp', 'purchase_price', 'selling_price', 'gst_rate'];

    /** Formats values for the audit log. */
    public static function readable(array $values): array
    {
        foreach ($values as $key => $value) {
            if ($key === 'gst_rate') {
                $values[$key] = $value === null ? '' : Units::formatRate($value) . '%';
            } elseif (in_array($key, self::PROTECTED, true)) {
                $values[$key] = Units::rupees($value);
            } elseif ($key === 'active') {
                $values[$key] = (bool) $value;
            }
        }
        return $values;
    }

    /**
     * Returns SQL and parameters for the medicine list.
     *
     * "stock" counts only unexpired batches, because only those can be sold. It counts
     * whole packs; the loose tablets of opened packs are in the columns ending in "_loose".
     * $view is "", "low", "expiring" or "incomplete".
     */
    public static function search(Db $db, string $text = '', string $view = '', bool $activeOnly = false): array
    {
        $today = Clock::today();
        $sql = '
            SELECT * FROM (
                SELECT p.*, COALESCE(p.reorder_level, ?) AS low_level,
                       COALESCE(SUM(CASE WHEN b.expiry_date >= ? THEN b.quantity_on_hand END), 0) AS stock,
                       COALESCE(SUM(CASE WHEN b.expiry_date < ? THEN b.quantity_on_hand END), 0)
                           AS expired_stock,
                       COALESCE(SUM(CASE WHEN b.expiry_date BETWEEN ? AND ? THEN b.quantity_on_hand END), 0)
                           AS expiring_stock,
                       COALESCE(SUM(CASE WHEN b.expiry_date IS NULL THEN b.quantity_on_hand END), 0)
                           AS undated_stock,
                       COALESCE(SUM(CASE WHEN b.expiry_date >= ? THEN b.loose_quantity END), 0) AS stock_loose,
                       COALESCE(SUM(CASE WHEN b.expiry_date < ? THEN b.loose_quantity END), 0)
                           AS expired_loose,
                       COALESCE(SUM(CASE WHEN b.expiry_date BETWEEN ? AND ? THEN b.loose_quantity END), 0)
                           AS expiring_loose,
                       COALESCE(SUM(CASE WHEN b.expiry_date IS NULL THEN b.loose_quantity END), 0)
                           AS undated_loose,
                       SUM((b.quantity_on_hand > 0 OR b.loose_quantity > 0) AND b.purchase_price IS NULL)
                           AS without_cost,
                       MIN(CASE WHEN (b.quantity_on_hand > 0 OR b.loose_quantity > 0) AND b.expiry_date >= ? THEN b.expiry_date END)
                           AS next_expiry
                FROM products p LEFT JOIN batches b ON b.product_id = p.id
                GROUP BY p.id
            ) WHERE 1 = 1';
        $perDate = [$today, $today, $today, Clock::addDays($today, self::EXPIRING_DAYS)];
        $params = [Settings::get($db, 'low_stock_level'), ...$perDate, ...$perDate, $today];
        if ($text !== '') {
            $sql .= " AND (name LIKE ? ESCAPE '\\' OR company LIKE ? ESCAPE '\\')";
            array_push($params, Db::like($text), Db::like($text));
        }
        $sql .= match ($view) {
            'low' => ' AND active = 1 AND stock <= low_level',
            'expiring' => ' AND (expiring_stock > 0 OR expiring_loose > 0)',
            'incomplete' => ' AND (mrp IS NULL OR purchase_price IS NULL OR undated_stock > 0 '
                . 'OR undated_loose > 0 OR without_cost > 0)',
            default => '',
        };
        if ($activeOnly) {
            $sql .= ' AND active = 1';
        }
        return ["$sql ORDER BY name, company, pack_size", $params];
    }

    public static function get(Db $db, int $id): array
    {
        return $db->row('SELECT * FROM products WHERE id = ?', [$id])
            ?? throw new NotFoundError('Medicine not found.');
    }

    private static function checkPrices(array $data): void
    {
        if ($data['selling_price'] !== null && $data['mrp'] !== null && $data['selling_price'] > $data['mrp']) {
            throw new ValidationError('Selling price must not be higher than MRP.');
        }
    }

    public static function checkUnitsPerPack(string $name, int $units): void
    {
        if ($units < 1 || $units > self::MAX_UNITS_PER_PACK) {
            throw new ValidationError("$name: tablets per strip must be between 1 and "
                . self::MAX_UNITS_PER_PACK . '.');
        }
    }

    /** Saves the tablets per strip that were asked for while billing. A known number is kept. */
    public static function learnUnitsPerPack(Db $db, Actor $actor, int $id, int $units): void
    {
        $product = self::get($db, $id);
        if ($product['units_per_pack'] === null) {
            self::checkUnitsPerPack($product['name'], $units);
            $db->update('products', $id, ['units_per_pack' => $units]);
            Audit::record($db, $actor, 'UPDATE', 'product', $id,
                ['medicine' => $product['name'], 'units_per_pack' => ''], ['units_per_pack' => $units]);
        }
    }

    private static function checkUnique(Db $db, array $data, int $id = 0): void
    {
        if ($db->row('SELECT 1 FROM products WHERE name = ? AND company = ? AND pack_size = ? AND id <> ?',
            [$data['name'], $data['company'], $data['pack_size'], $id])) {
            throw new ValidationError('A medicine with this name, company and pack size already exists.');
        }
    }

    /** Throws unless the data can be saved as a new medicine, or as the medicine $id. */
    public static function check(Db $db, array $data, int $id = 0): void
    {
        self::checkPrices($data);
        if ($data['units_per_pack'] !== null) {
            self::checkUnitsPerPack($data['name'], $data['units_per_pack']);
        }
        self::checkUnique($db, $data, $id);
    }

    /** Inserts without an audit entry. Used by create() and the Excel import. */
    public static function insert(Db $db, array $data): int
    {
        self::check($db, $data);
        return $db->insert('products', $data + ['created_at' => Clock::timestamp()]);
    }

    public static function create(Db $db, Actor $actor, array $data): int
    {
        return $db->transaction(static function () use ($db, $actor, $data): int {
            $id = self::insert($db, $data);
            Audit::record($db, $actor, 'CREATE', 'product', $id, new: self::readable($data));
            return $id;
        });
    }

    /** Returns the changed fields as [old values, new values]. */
    public static function changes(array $current, array $data): array
    {
        $old = $new = [];
        foreach ($data as $key => $value) {
            if ($current[$key] !== $value) {
                [$old[$key], $new[$key]] = [$current[$key], $value];
            }
        }
        return [$old, $new];
    }

    /** Writes fields that changes() found. The names come from BLANK. */
    public static function writeChanges(Db $db, int $id, array $new): void
    {
        if ($new) {
            $db->update('products', $id, $new);
        }
        if (!empty($new['purchase_price'])) {
            self::fillUnknownCosts($db, $id, $new['purchase_price']);
        }
    }

    /**
     * Uses a newly known purchase price wherever it was missing, also in old sales.
     * Only empty values are filled, so the profit of these sales becomes known.
     */
    private static function fillUnknownCosts(Db $db, int $id, int $price): void
    {
        $db->run('UPDATE batches SET purchase_price = ? WHERE product_id = ? AND purchase_price IS NULL',
            [$price, $id]);
        $db->run('UPDATE bill_items SET purchase_price = ? WHERE purchase_price IS NULL '
            . 'AND batch_id IN (SELECT id FROM batches WHERE product_id = ?)', [$price, $id]);
    }

    /**
     * Prices that can be filled in without the admin PIN, because nobody knew them yet.
     *
     * A selling price counts as known as soon as there is an MRP, which is charged without one. Batches with
     * own prices would keep them, so somebody with the PIN has to decide about these.
     *
     * @return list<string>
     */
    public static function unknownPrices(array $product, int $ownPrices): array
    {
        $open = $product['purchase_price'] ? [] : ['purchase_price'];
        if (!$product['mrp'] && !$ownPrices) {
            $open[] = 'mrp';
            if (!$product['selling_price']) {
                $open[] = 'selling_price';
            }
        }
        return $open;
    }

    /** True when the changes $new of a medicine need the admin PIN and a reason. */
    public static function needsPin(Db $db, array $current, array $new): bool
    {
        return (bool) array_diff(array_intersect(array_keys($new), self::PROTECTED),
            self::unknownPrices($current, Stock::countOwnPrices($db, $current['id'])));
    }

    /**
     * Saves changes. Changes of known prices and of GST need the admin PIN and a reason.
     *
     * $updateBatches also applies new prices to batches in stock, for when the old
     * prices were simply wrong. Otherwise these batches keep the prices they have.
     * Returns false when nothing changed.
     */
    public static function update(Db $db, Actor $actor, int $id, array $data, string $pin = '',
                                  string $reason = '', bool $updateBatches = false): bool
    {
        self::check($db, $data, $id);
        $current = self::get($db, $id);
        $authorised = self::needsPin($db, $current, self::changes($current, $data)[1]);
        if ($authorised) {
            $reason = Audit::requireReason($reason);
            Pin::verify($db, $pin);
        }
        return self::save($db, $actor, $id, $data, $authorised, $reason, $updateBatches);
    }

    /**
     * Saves changes like update(), but leaves the PIN to the caller: $authorised tells that it was entered.
     *
     * $requestedBy is the user who asked for the changes, when $actor only approved them.
     */
    public static function save(Db $db, Actor $actor, int $id, array $data, bool $authorised, string $reason = '',
                                bool $updateBatches = false, string $requestedBy = ''): bool
    {
        return $db->transaction(static function () use ($db, $actor, $id, $data, $reason, $updateBatches, $authorised,
                                                        $requestedBy): bool {
            $current = self::get($db, $id);
            [$old, $new] = self::changes($current, $data);
            if (!$authorised && self::needsPin($db, $current, $new)) {
                throw new ValidationError('The medicine was changed meanwhile. Please reload the page.');
            }
            if (!$new) {
                return false;
            }
            self::check($db, $data, $id);
            // Without the PIN, only unknown prices were filled in. The batches in stock follow them anyway.
            $salePricesChange = $authorised && (array_key_exists('mrp', $new) || array_key_exists('selling_price', $new));
            $costChanges = $authorised && !empty($new['purchase_price']);
            if ($salePricesChange && !$updateBatches) {
                Stock::keepPrices($db, $id, $current['mrp'], $current['selling_price']);
            }
            self::writeChanges($db, $id, $new);
            $logged = self::readable($new);
            if ($updateBatches && $costChanges) {
                $db->run('UPDATE batches SET purchase_price = ? WHERE product_id = ? '
                    . 'AND (quantity_on_hand > 0 OR loose_quantity > 0)', [$data['purchase_price'], $id]);
            }
            if ($updateBatches && $salePricesChange) {
                $db->run('UPDATE batches SET mrp = NULL, selling_price = NULL '
                    . 'WHERE product_id = ? AND (quantity_on_hand > 0 OR loose_quantity > 0)', [$id]);
            }
            if ($updateBatches && ($salePricesChange || $costChanges)) {
                $logged['applied_to_stock'] = 'yes';
            }
            if ($requestedBy !== '') {
                $logged['requested_by'] = $requestedBy;
            }
            Audit::record($db, $actor, 'UPDATE', 'product', $id,
                ['medicine' => $data['name']] + self::readable($old), $logged, $authorised ? $reason : '');
            return true;
        });
    }
}
