<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Units;
use MedCare\ValidationError;

/** Batches and the stock ledger. All stock changes go through move(). */
final class Stock
{
    public const MAX_BATCH_NO_LENGTH = 50;

    /**
     * Records one stock movement: whole packs and loose tablets of opened packs.
     * A database trigger updates quantity_on_hand and loose_quantity.
     */
    public static function move(Db $db, Actor $actor, int $batchId, string $type, int $quantity,
                                string $reference = '', int $loose = 0): void
    {
        if (!$quantity && !$loose) {
            return;
        }
        try {
            $db->insert('stock_ledger', ['batch_id' => $batchId, 'movement_type' => $type, 'quantity' => $quantity,
                'loose' => $loose, 'reference' => $reference, 'created_at' => Clock::timestamp(), 'created_by' => $actor->id]);
        } catch (\PDOException $error) {
            if (preg_match('/quantity_on_hand|loose_quantity/', $error->getMessage())) {
                throw new ValidationError('There is not enough stock in this batch.');
            }
            throw $error;
        }
    }

    /** Sells loose tablets: first those of opened packs, then from newly opened packs. */
    public static function sellLoose(Db $db, Actor $actor, int $batchId, int $tablets, int $packUnits,
                                     string $reference): void
    {
        $missing = max(0, $tablets - self::getBatch($db, $batchId)['loose_quantity']);
        $opened = intdiv($missing + $packUnits - 1, $packUnits);
        self::move($db, $actor, $batchId, 'SALE', -$opened, $reference, $opened * $packUnits - $tablets);
    }

    public static function getBatch(Db $db, int $id): array
    {
        return $db->row('SELECT b.*, p.name AS product_name, p.units_per_pack FROM batches b '
            . 'JOIN products p ON p.id = b.product_id WHERE b.id = ?', [$id])
            ?? throw new NotFoundError('Batch not found.');
    }

    /**
     * Adds stock to a new or existing batch and returns the batch id.
     *
     * When an existing batch is received at another price, its cost becomes the
     * average weighted by quantity. An unknown expiry date or cost is filled in.
     */
    public static function receive(Db $db, Actor $actor, int $productId, string $batchNo, ?string $expiryDate,
                                   int $quantity, ?int $purchasePrice, string $type, string $reference,
                                   string $vendor = ''): int
    {
        $batch = $db->row('SELECT * FROM batches WHERE product_id = ? AND batch_no = ?', [$productId, $batchNo]);
        if ($batch) {
            if ($batch['expiry_date'] && $expiryDate && $batch['expiry_date'] !== $expiryDate) {
                throw new ValidationError("Batch $batchNo already exists with expiry date {$batch['expiry_date']}.");
            }
            $batchId = $batch['id'];
            $onHand = $batch['quantity_on_hand'];
            $cost = $batch['purchase_price'] ?: $purchasePrice;
            // Weighted by tablets when the pack size is known, so that loose ones count too.
            $units = $db->value('SELECT units_per_pack FROM products WHERE id = ?', [$productId]);
            $old = $units ? $onHand * $units + $batch['loose_quantity'] : $onHand;
            $added = $quantity * ($units ?? 1);
            if ($batch['purchase_price'] && $purchasePrice && $old + $added > 0) {
                $cost = Units::divideHalfUp($batch['purchase_price'] * $old + $purchasePrice * $added,
                    $old + $added);
            }
            $db->update('batches', $batchId, ['purchase_price' => $cost, 'vendor' => $vendor ?: $batch['vendor'],
                'expiry_date' => $batch['expiry_date'] ?: $expiryDate]);
        } else {
            $batchId = $db->insert('batches', ['product_id' => $productId, 'batch_no' => $batchNo,
                'expiry_date' => $expiryDate, 'purchase_price' => $purchasePrice, 'vendor' => $vendor]);
        }
        self::move($db, $actor, $batchId, $type, $quantity, $reference);
        return $batchId;
    }

    /** Corrects the stock of a batch to a counted quantity. Null keeps the loose tablets. */
    public static function adjust(Db $db, Actor $actor, int $batchId, int $newQuantity, string $pin,
                                  string $reason, ?int $newLoose = null): void
    {
        $reason = Audit::requireReason($reason);
        Pin::verify($db, $pin);
        $db->transaction(static function () use ($db, $actor, $batchId, $newQuantity, $newLoose, $reason): void {
            $batch = self::getBatch($db, $batchId);
            $difference = $newQuantity - $batch['quantity_on_hand'];
            $newLoose ??= $batch['loose_quantity'];
            $looseDifference = $newLoose - $batch['loose_quantity'];
            if (!$difference && !$looseDifference) {
                throw new ValidationError('The new quantity is the same as the current stock.');
            }
            self::move($db, $actor, $batchId, 'ADJUSTMENT', $difference, $reason, $looseDifference);
            Audit::record($db, $actor, 'STOCK_ADJUSTMENT', 'batch', $batchId,
                self::label($batch)
                    + ['quantity' => Units::stockText($batch['quantity_on_hand'], $batch['loose_quantity'])],
                ['quantity' => Units::stockText($newQuantity, $newLoose)], $reason);
        });
    }

    private static function label(array $batch): array
    {
        return ['medicine' => $batch['product_name'], 'batch_no' => $batch['batch_no']];
    }

    public static function checkUndated(array $batch): void
    {
        if ($batch['expiry_date']) {
            throw new ValidationError('This batch already has an expiry date.');
        }
    }

    /**
     * Fills in a missing expiry date. A date that is already known cannot be changed.
     * $requestedBy is the user who asked for it, when $actor only approved it.
     */
    public static function setExpiry(Db $db, Actor $actor, int $batchId, string $expiryDate,
                                     string $requestedBy = ''): void
    {
        $db->transaction(static function () use ($db, $actor, $batchId, $expiryDate, $requestedBy): void {
            $batch = self::getBatch($db, $batchId);
            self::checkUndated($batch);
            $db->update('batches', $batchId, ['expiry_date' => $expiryDate]);
            Audit::record($db, $actor, 'SET_EXPIRY', 'batch', $batchId,
                self::label($batch) + ['expiry_date' => ''],
                ['expiry_date' => $expiryDate] + ($requestedBy === '' ? [] : ['requested_by' => $requestedBy]));
        });
    }

    /** Batches in the order they are sold. list_mrp and rate are the prices that apply. */
    public static function batchesOf(Db $db, int $productId): array
    {
        return $db->all('SELECT b.*, v.mrp AS list_mrp, v.rate FROM batches b '
            . 'JOIN batch_prices v ON v.batch_id = b.id WHERE b.product_id = ? '
            . 'ORDER BY b.expiry_date IS NULL, b.expiry_date, b.id', [$productId]);
    }

    /** Number of batches in stock that do not follow the prices of the medicine. */
    public static function countOwnPrices(Db $db, int $productId): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM batches WHERE product_id = ? '
            . 'AND (quantity_on_hand > 0 OR loose_quantity > 0) AND (mrp > 0 OR selling_price > 0)', [$productId]);
    }

    /** The batch that the next sale is taken from. */
    public static function nextBatch(Db $db, int $productId): ?array
    {
        foreach (self::batchesOf($db, $productId) as $batch) {
            if (($batch['quantity_on_hand'] > 0 || $batch['loose_quantity'] > 0)
                    && ($batch['expiry_date'] ?? '') >= Clock::today()) {
                return $batch;
            }
        }
        return null;
    }

    /** Fixes the old prices on batches in stock before the prices of the medicine change. */
    public static function keepPrices(Db $db, int $productId, ?int $mrp, ?int $sellingPrice): void
    {
        $db->run('UPDATE batches SET mrp = ?, selling_price = ? WHERE product_id = ? '
            . 'AND (quantity_on_hand > 0 OR loose_quantity > 0) AND mrp IS NULL AND selling_price IS NULL',
            [$mrp, $sellingPrice, $productId]);
    }

    /**
     * Changes the prices of one batch. Without MRP and selling price it follows the medicine.
     *
     * @param array{mrp: ?int, selling_price: ?int, purchase_price: ?int} $new
     */
    public static function setPrices(Db $db, Actor $actor, int $batchId, array $new, string $pin,
                                     string $reason): void
    {
        $reason = Audit::requireReason($reason);
        if ($new['mrp'] && $new['selling_price'] && $new['selling_price'] > $new['mrp']) {
            throw new ValidationError('Selling price must not be higher than MRP.');
        }
        Pin::verify($db, $pin);
        $db->transaction(static function () use ($db, $actor, $batchId, $new, $reason): void {
            $batch = self::getBatch($db, $batchId);
            $old = [];
            foreach ($new as $key => $value) {
                $old[$key] = $batch[$key];
            }
            if ($old === $new) {
                throw new ValidationError('The prices are the same as before.');
            }
            $db->update('batches', $batchId, $new);
            $db->run('UPDATE bill_items SET purchase_price = ? WHERE batch_id = ? AND purchase_price IS NULL',
                [$new['purchase_price'], $batchId]);
            Audit::record($db, $actor, 'BATCH_PRICES', 'batch', $batchId,
                self::label($batch) + array_map(Units::rupees(...), $old),
                array_map(Units::rupees(...), $new), $reason);
        });
    }

    /** SQL and parameters for all stock movements of a medicine. */
    public static function ledger(int $productId): array
    {
        return ['SELECT l.*, b.batch_no, u.username FROM stock_ledger l JOIN batches b ON b.id = l.batch_id '
            . 'LEFT JOIN users u ON u.id = l.created_by WHERE b.product_id = ? ORDER BY l.id DESC', [$productId]];
    }

    /** Batches past their expiry date that still have stock. */
    public static function expired(Db $db): array
    {
        return $db->all('SELECT b.*, p.name AS product_name, p.company, v.cost_value FROM batches b '
            . 'JOIN products p ON p.id = b.product_id JOIN batch_values v ON v.batch_id = b.id '
            . 'WHERE b.expiry_date < ? AND (b.quantity_on_hand > 0 OR b.loose_quantity > 0) ORDER BY b.expiry_date, p.name',
            [Clock::today()]);
    }

    /** Removes the whole stock of expired batches. Returns the number of batches. */
    public static function writeOff(Db $db, Actor $actor, array $batchIds, string $pin, string $reason): int
    {
        $reason = Audit::requireReason($reason);
        $batchIds = array_unique($batchIds);
        if (!$batchIds) {
            throw new ValidationError('Please select at least one batch.');
        }
        Pin::verify($db, $pin);
        $db->transaction(static function () use ($db, $actor, $batchIds, $reason): void {
            $expired = array_column(self::expired($db), null, 'id');
            foreach ($batchIds as $id) {
                $batch = $expired[$id]
                    ?? throw new ValidationError('A selected batch is not expired or has no stock.');
                self::move($db, $actor, $id, 'EXPIRY_WRITE_OFF', -$batch['quantity_on_hand'], $reason,
                    -$batch['loose_quantity']);
                Audit::record($db, $actor, 'EXPIRY_WRITE_OFF', 'batch', $id,
                    self::label($batch)
                        + ['quantity' => Units::stockText($batch['quantity_on_hand'], $batch['loose_quantity'])],
                    ['quantity' => 0], $reason);
            }
        });
        return count($batchIds);
    }
}
