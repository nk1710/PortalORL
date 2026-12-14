<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Clock;
use MedCare\Db;

/** Rows of the reports about payments, returns, expenses, bank deposits and purchases. */
final class MoneyReports
{
    private static function between(Db $db, string $sql, string $start, string $end, string $order): array
    {
        return $db->all("SELECT * FROM ($sql) WHERE happened_at >= ? AND happened_at < ? ORDER BY $order",
            [$start, Clock::addDays($end, 1)]);
    }

    /** Keeps the rows with one payment mode. An empty mode keeps all. */
    public static function ofMode(array $rows, string $mode, string $key = 'payment_mode'): array
    {
        return $mode === '' ? $rows
            : array_values(array_filter($rows, static fn (array $row): bool => $row[$key] === $mode));
    }

    public static function payments(Db $db, string $start, string $end, string $mode = ''): array
    {
        return self::ofMode(self::between($db, "SELECT m.happened_at, SUBSTR(m.happened_at, 12, 5) AS time, b.bill_no,
                COALESCE(c.name, 'Walk-in') AS name, CASE WHEN m.amount < 0 THEN 'Money back' ELSE 'Received' END AS kind,
                m.payment_mode, m.amount, u.username
            FROM money_lines m JOIN bills b ON b.id = m.bill_id LEFT JOIN customers c ON c.id = b.customer_id
            JOIN users u ON u.id = m.created_by", $start, $end, 'happened_at, bill_no'), $mode);
    }

    /** One row per returned medicine, including the medicines of cancelled bills. */
    public static function returns(Db $db, string $start, string $end): array
    {
        return self::between($db, "SELECT r.created_at AS happened_at, ri.id, b.bill_no,
                COALESCE(c.name, 'Walk-in') AS name, i.product_name, t.batch_no,
                ri.quantity || CASE WHEN i.pack_units > 1 THEN ' loose' ELSE '' END AS quantity, ri.amount,
                CASE WHEN r.cash_refund > 0 THEN r.refund_mode ELSE 'Due reduced' END AS refund_mode,
                CASE WHEN r.is_cancel THEN 'Bill cancelled' ELSE 'Return' END AS kind, r.reason, u.username
            FROM return_items ri JOIN returns r ON r.id = ri.return_id JOIN bills b ON b.id = r.bill_id
            JOIN bill_items i ON i.id = ri.bill_item_id JOIN batches t ON t.id = i.batch_id
            LEFT JOIN customers c ON c.id = b.customer_id JOIN users u ON u.id = r.created_by",
            $start, $end, 'happened_at, id');
    }

    public static function expenses(Db $db, string $start, string $end, string $mode = ''): array
    {
        return self::ofMode(self::between($db, 'SELECT e.entry_date AS happened_at, e.id, e.category, e.description,
                e.paid_to, e.payment_mode, e.amount, u.username
            FROM expenses e JOIN users u ON u.id = e.created_by WHERE e.cancelled_at IS NULL',
            $start, $end, 'happened_at, id'), $mode);
    }

    public static function deposits(Db $db, string $start, string $end): array
    {
        return self::between($db, "SELECT d.entry_date AS happened_at, d.id, d.bank, d.reference, d.amount,
                CASE WHEN d.proof = '' THEN 'No' ELSE 'Yes' END AS proof, u.username
            FROM bank_deposits d JOIN users u ON u.id = d.created_by WHERE d.cancelled_at IS NULL",
            $start, $end, 'happened_at, id');
    }

    public static function purchases(Db $db, string $start, string $end): array
    {
        return self::between($db, 'SELECT p.purchase_date AS happened_at, p.id, p.supplier, p.invoice_no,
                COUNT(i.id) AS items, p.total, u.username
            FROM purchases p LEFT JOIN purchase_items i ON i.purchase_id = p.id
            JOIN users u ON u.id = p.created_by GROUP BY p.id', $start, $end, 'happened_at, id');
    }
}
