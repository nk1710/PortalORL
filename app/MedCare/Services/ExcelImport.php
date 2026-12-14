<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Spreadsheet\Sheet;
use MedCare\ValidationError;

/** Excel import, last step: writes a confirmed plan to the database. */
final class ExcelImport
{
    /**
     * Imports all valid rows in one transaction, or nothing at all.
     *
     * The plan is built again inside the transaction. The import stops when the
     * result differs from what the user saw.
     */
    public static function apply(Db $db, Actor $actor, Sheet $sheet, array $mapping, array $basis,
                                 string $expectedDigest, string $fileName, string $pin, string $reason): ImportPlan
    {
        $reason = Audit::requireReason($reason);
        Pin::verify($db, $pin);
        return $db->transaction(static function () use ($db, $actor, $sheet, $mapping, $basis, $expectedDigest,
                                                        $fileName, $reason): ImportPlan {
            $plan = ImportPlan::build($db, $sheet, $mapping, $basis);
            if (!hash_equals($plan->digest(), $expectedDigest)) {
                throw new ValidationError('Medicines or stock changed since the preview was made. '
                    . 'Please check the new preview and confirm again.');
            }
            if (!$plan->rows) {
                throw new ValidationError('There are no valid rows to import.');
            }
            $reference = 'Excel import ' . Clock::timestamp();
            $created = [];
            // A medicine is written before the batches of its other rows.
            foreach ($plan->rows as $row) {
                $productId = self::applyProduct($db, $row, $created);
                [$old, $new] = self::applyBatch($db, $actor, $row, $productId, $reference);
                if ($row['product_id'] && ($row['new'] || $new)) {
                    Audit::record($db, $actor, 'EXCEL_UPDATE', 'product', $productId,
                        ['medicine' => $row['product']['name']] + ImportPlan::readable($row['old']) + $old,
                        ImportPlan::readable($row['new']) + $new, $reason);
                }
            }
            Audit::record($db, $actor, 'EXCEL_IMPORT', 'import', new: [
                'file' => $fileName, 'created' => $plan->count('Create'), 'updated' => $plan->count('Update'),
                'unchanged' => $plan->count('No change'), 'skipped_invalid' => count($plan->errors),
            ], reason: $reason);
            return $plan;
        });
    }

    private static function applyProduct(Db $db, array $row, array &$created): int
    {
        $product = $row['product'];
        $key = mb_strtolower(json_encode([$product['name'], $product['company'], $product['pack_size']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if ($row['is_new_product']) {
            $created[$key] = Products::insert($db, $product);
        }
        $id = $row['product_id'] ?? $created[$key];
        if ($row['new']) {
            if ($row['keeps_batch_prices']) {
                $current = Products::get($db, $id);
                Stock::keepPrices($db, $id, $current['mrp'], $current['selling_price']);
            }
            Products::writeChanges($db, $id, $row['new']);
        }
        return $id;
    }

    /** Writes the batch of a row. Returns old and new values for the audit log. */
    private static function applyBatch(Db $db, Actor $actor, array $row, int $productId, string $reference): array
    {
        [$values, $new] = [$row['parsed'], $row['batch_new']];
        if ($row['adds_batch']) {
            $batchId = Stock::receive($db, $actor, $productId, $row['batch_no'], $values['expiry_date'],
                $values['quantity'] ?? 0, $values['purchase_price'], 'ADJUSTMENT', $reference, $values['vendor']);
            Stock::move($db, $actor, $batchId, 'ADJUSTMENT', 0, $reference, $values['loose_quantity']);
        } elseif ($row['batch_id']) {
            $batchId = $row['batch_id'];
            $change = static fn (string $key): int => isset($new[$key]) ? $new[$key] - $row['batch_old'][$key] : 0;
            Stock::move($db, $actor, $batchId, 'ADJUSTMENT', $change('quantity'), $reference,
                $change('loose_quantity'));
            if ($row['batch_prices']) {
                // Always written, because keepPrices() may just have changed them.
                $new = array_combine(ImportPlan::PRICE_KEYS, $row['batch_prices']) + $new;
            }
        } else {
            return [[], []];
        }
        unset($new['quantity'], $new['loose_quantity']);
        if ($new) {
            $db->update('batches', $batchId, $new); // names from ImportPlan::planBatch()
        }
        if (!$row['adds_batch'] && !$row['batch_new']) {
            return [[], []];
        }
        return [self::label($row, $row['batch_old']), self::label($row, $row['batch_new'])];
    }

    private static function label(array $row, array $values): array
    {
        $result = ['batch_no' => $row['batch_no']];
        foreach (ImportPlan::readable($values) as $key => $value) {
            $result["batch_$key"] = $value;
        }
        return $result;
    }
}
