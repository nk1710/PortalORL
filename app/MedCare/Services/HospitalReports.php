<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Clock;
use MedCare\Db;
use MedCare\Units;

/**
 * The four report formats used by the hospital.
 *
 * Column names and order follow the hospital's Excel templates. Returns appear as
 * negative rows on the day of the return, so the tax totals are right.
 */
final class HospitalReports
{
    /** IGST applies to sales to other states. The store sells over the counter only. */
    private const NO_IGST = 0;

    private const BILLS_AND_RETURNS = '
        SELECT b.id, b.bill_no, 0 AS is_return, b.bill_date AS happened_at, b.bill_type, b.patient_no,
               b.doctor_name, b.payment_mode, b.created_by, b.customer_id, b.subtotal, b.discount,
               SUM(i.taxable_amount) AS taxable, b.gst_total AS gst, b.total, a.paid, a.due
        FROM bills b JOIN bill_items i ON i.bill_id = b.id
        JOIN bill_balances a ON a.bill_id = b.id GROUP BY b.id
        UNION ALL
        SELECT b.id, b.bill_no, 1, r.created_at, b.bill_type, b.patient_no, b.doctor_name,
               b.payment_mode, r.created_by, b.customer_id, b.subtotal, b.discount,
               -SUM(ri.taxable_amount), -SUM(ri.gst_amount), -r.refund_total, -r.cash_refund, 0
        FROM returns r JOIN return_items ri ON ri.return_id = r.id
        JOIN bills b ON b.id = r.bill_id GROUP BY r.id';

    /** Puts a serial number in front of every row. */
    private static function number(array $rows): array
    {
        foreach ($rows as $index => $row) {
            $rows[$index] = ['serial' => $index + 1] + $row;
        }
        return $rows;
    }

    /** Splits GST into SGST and CGST, also for the negative amounts of returns. */
    private static function halves(int $gst): array
    {
        $cgst = intdiv($gst, 2);
        return ['igst' => self::NO_IGST, 'sgst' => $gst - $cgst, 'cgst' => $cgst];
    }

    private static function invoice(array $row): string
    {
        return $row['bill_no'] . ($row['is_return'] ? ' (Return)' : '');
    }

    private static function bills(Db $db, string $start, string $end): array
    {
        $rows = $db->all("SELECT x.*, COALESCE(c.name, 'Walk-in') AS name, c.phone, c.address, u.username "
            . 'FROM (' . self::BILLS_AND_RETURNS . ') x '
            . 'LEFT JOIN customers c ON c.id = x.customer_id JOIN users u ON u.id = x.created_by '
            . 'WHERE x.happened_at >= ? AND x.happened_at < ? '
            . 'ORDER BY x.happened_at, x.id, x.is_return', [$start, Clock::addDays($end, 1)]);
        return array_map(static fn (array $row): array => $row + ['invoice' => self::invoice($row)], $rows);
    }

    public static function gstSales(Db $db, string $start, string $end): array
    {
        return self::number(array_map(static fn (array $row): array => $row + self::halves($row['gst']),
            self::bills($db, $start, $end)));
    }

    public static function sales(Db $db, string $start, string $end, string $mode = ''): array
    {
        return self::number(array_map(static fn (array $row): array => [
            'patient' => implode(': ', array_filter([$row['bill_type'], $row['patient_no']],
                static fn (string $part): bool => $part !== '')),
            'doctor_name' => $row['doctor_name'] === '' ? 'NA' : $row['doctor_name'],
            'discount_rate' => $row['subtotal']
                ? Units::divideHalfUp($row['discount'] * Units::RATE_SCALE, $row['subtotal']) : 0,
            'round_off' => $row['total'] - $row['taxable'] - $row['gst'],
            'mode' => $row['payment_mode'] === 'UPI' ? 'UPI' : ucfirst(strtolower($row['payment_mode'])),
        ] + $row, MoneyReports::ofMode(self::bills($db, $start, $end), $mode)));
    }

    public static function hsnTax(Db $db, string $start, string $end): array
    {
        $rows = $db->all('
            SELECT * FROM (
                SELECT i.id, i.product_name, b.bill_no, 0 AS is_return, b.bill_date AS happened_at,
                       b.bill_type, b.doctor_name, i.hsn_code, t.expiry_date, i.unit, i.quantity,
                       i.gst_rate, i.taxable_amount AS taxable, i.gst_amount AS gst, i.amount
                FROM bill_items i JOIN bills b ON b.id = i.bill_id JOIN batches t ON t.id = i.batch_id
                UNION ALL
                SELECT i.id, i.product_name, b.bill_no, 1, r.created_at, b.bill_type, b.doctor_name,
                       i.hsn_code, t.expiry_date, i.unit, -ri.quantity, i.gst_rate,
                       -ri.taxable_amount, -ri.gst_amount, -ri.amount
                FROM return_items ri JOIN returns r ON r.id = ri.return_id
                JOIN bill_items i ON i.id = ri.bill_item_id JOIN bills b ON b.id = i.bill_id
                JOIN batches t ON t.id = i.batch_id
            ) WHERE happened_at >= ? AND happened_at < ?
            ORDER BY hsn_code, happened_at, id', [$start, Clock::addDays($end, 1)]);
        return self::number(array_map(static fn (array $row): array => $row
            + ['invoice' => self::invoice($row)] + self::halves($row['gst']), $rows));
    }

    /** Current stock, one row per batch. */
    public static function stockItems(Db $db): array
    {
        $rows = $db->all('
            SELECT p.name, p.unit, b.vendor, b.batch_no, p.hsn_code, b.expiry_date, p.gst_rate,
                   v.mrp, b.quantity_on_hand AS quantity, b.loose_quantity AS loose, w.mrp_value AS sale_value,
                   b.purchase_price, w.cost_value AS purchase_value
            FROM batches b JOIN products p ON p.id = b.product_id
            JOIN batch_prices v ON v.batch_id = b.id
            JOIN batch_values w ON w.batch_id = b.id
            WHERE b.quantity_on_hand > 0 OR b.loose_quantity > 0 ORDER BY p.name, p.company, b.expiry_date IS NULL,
                     b.expiry_date, b.id');
        return self::number(array_map(static function (array $row): array {
            $rate = $row['gst_rate'];
            $half = $rate === null ? null : Units::divideHalfUp($rate, 2);
            return $row + ['sgst_rate' => $half, 'cgst_rate' => $rate === null ? null : $rate - $half,
                'igst_rate' => $rate === null ? null : self::NO_IGST];
        }, $rows));
    }
}
