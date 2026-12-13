<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\ValidationError;

/** Incoming stock from suppliers. */
final class Purchases
{
    /**
     * Saves a purchase and adds its stock in one transaction.
     *
     * The cost of each batch comes from the purchase. With $updatePrices the
     * purchase price of the medicine changes too, which needs the admin PIN.
     *
     * @param list<array{product_id: int, batch_no: string, expiry_date: string, quantity: int,
     *     purchase_price: int}> $lines
     */
    public static function record(Db $db, Actor $actor, string $supplier, string $invoiceNo, string $purchaseDate,
                                  array $lines, bool $updatePrices = false, string $pin = '',
                                  string $reason = ''): int
    {
        self::check($purchaseDate, $lines);
        if ($updatePrices) {
            $reason = Audit::requireReason($reason);
            Pin::verify($db, $pin);
        }
        return $db->transaction(static function () use ($db, $actor, $supplier, $invoiceNo, $purchaseDate, $lines,
                                                        $updatePrices, $reason): int {
            if ($db->row('SELECT 1 FROM purchases WHERE supplier = ? AND invoice_no = ?', [$supplier, $invoiceNo])) {
                throw new ValidationError("Invoice $invoiceNo of $supplier is already recorded.");
            }
            $total = array_sum(array_map(
                static fn (array $line): int => $line['quantity'] * $line['purchase_price'], $lines));
            $id = $db->insert('purchases', ['supplier' => $supplier, 'invoice_no' => $invoiceNo,
                'purchase_date' => $purchaseDate, 'total' => $total, 'created_at' => Clock::timestamp(),
                'created_by' => $actor->id]);
            foreach ($lines as $line) {
                $product = Products::get($db, $line['product_id']);
                $db->insert('purchase_items', ['purchase_id' => $id] + $line);
                Stock::receive($db, $actor, $line['product_id'], $line['batch_no'], $line['expiry_date'],
                    $line['quantity'], $line['purchase_price'], 'PURCHASE', "Invoice $invoiceNo, $supplier",
                    $supplier);
                if ($updatePrices && $product['purchase_price'] !== $line['purchase_price']) {
                    $new = ['purchase_price' => $line['purchase_price']];
                    $old = ['purchase_price' => $product['purchase_price']];
                    Products::writeChanges($db, $line['product_id'], $new);
                    Audit::record($db, $actor, 'UPDATE', 'product', $line['product_id'],
                        ['medicine' => $product['name']] + Products::readable($old),
                        Products::readable($new), $reason);
                }
            }
            Audit::record($db, $actor, 'CREATE', 'purchase', $id,
                new: ['supplier' => $supplier, 'invoice_no' => $invoiceNo, 'items' => count($lines)]);
            return $id;
        });
    }

    private static function check(string $purchaseDate, array $lines): void
    {
        $errors = [];
        if (!$lines) {
            $errors[] = 'Please add at least one medicine.';
        }
        if ($purchaseDate > Clock::today()) {
            $errors[] = 'The purchase date must not be in the future.';
        }
        foreach ($lines as $index => $line) {
            if ($line['expiry_date'] < Clock::today()) {
                $errors[] = 'Line ' . ($index + 1) . ': the expiry date is in the past.';
            }
        }
        if ($errors) {
            throw new ValidationError($errors);
        }
    }

    public static function get(Db $db, int $id): array
    {
        return $db->row('SELECT p.*, u.username FROM purchases p JOIN users u ON u.id = p.created_by '
            . 'WHERE p.id = ?', [$id]) ?? throw new NotFoundError('Purchase not found.');
    }

    public static function items(Db $db, int $id): array
    {
        return $db->all('SELECT i.*, p.name, p.company FROM purchase_items i '
            . 'JOIN products p ON p.id = i.product_id WHERE i.purchase_id = ? ORDER BY i.id', [$id]);
    }

    /** Returns SQL and parameters for the list of purchases. */
    public static function search(string $text = ''): array
    {
        $sql = 'SELECT * FROM purchases';
        $params = [];
        if ($text !== '') {
            $sql .= " WHERE supplier LIKE ? ESCAPE '\\' OR invoice_no LIKE ? ESCAPE '\\'";
            $params = [Db::like($text), Db::like($text)];
        }
        return ["$sql ORDER BY purchase_date DESC, id DESC", $params];
    }
}
