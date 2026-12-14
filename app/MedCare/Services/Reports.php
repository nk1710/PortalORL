<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Clock;
use MedCare\Db;
use MedCare\Units;
use MedCare\Spreadsheet\XlsxWriter;

/**
 * Reports. Each one has the same structure for the screen, PDF, Excel and CSV.
 *
 * Sales figures are net of returns. Profit is the amount paid minus the batch cost.
 * A column is written as [key, label, kind, has a total]. Kinds: text, date, month,
 * number, money, percent and rate.
 */
final class Reports
{
    private const EXPIRY_DAYS = 90;
    private const NUMERIC = ['number', 'money', 'percent', 'rate'];
    private const PROFIT_NOTE = 'Profit is the amount paid minus the purchase price, both including GST. '
        . 'GST payable and other shop expenses are not deducted. '
        . 'Rounding of bills to whole rupees is not included.';
    private const MEDICINE = [['name', 'Medicine'], ['company', 'Company']];
    private const VALUES = [['cost_value', 'Value at purchase price', 'money', true],
        ['mrp_value', 'Value at MRP', 'money', true]];
    private const PERIOD = [['bills', 'Bills', 'number', true], ['sales', 'Sales', 'money', true],
        ['returns', 'Returns', 'money', true], ['net_sales', 'Net sales', 'money', true],
        ['gst', 'GST included', 'money', true], ['profit', 'Profit', 'money', true]];

    private const COLLECTION = [['cash', 'Cash', 'money', true], ['upi', 'UPI', 'money', true],
        ['card', 'Card', 'money', true], ['total', 'Total received', 'money', true],
        ['refunds', 'Money back', 'money', true], ['expenses', 'Cash expenses', 'money', true],
        ['deposited', 'Put in bank', 'money', true], ['cash_left', 'Cash left', 'money', true]];
    private const COLLECTION_NOTE = 'Cash, UPI and Card are the money received minus the money given back. '
        . 'Cash left is the cash minus cash expenses and minus the cash put in the bank in the same period.';
    /** The order in the list of reports */
    public const GROUPS = [
        'Money' => ['collection-by-day', 'collection-by-week', 'collection-by-month', 'payments', 'expenses',
            'bank-deposits'],
        'Sales' => ['sale-report', 'sales-by-day', 'sales-by-month', 'sales-by-item', 'profit', 'returns'],
        'Tax' => ['gst-sale-report', 'hsn-tax-report'],
        'Stock and purchases' => ['purchases', 'stock-report', 'expiry', 'stock-valuation'],
    ];

    /** @return array<string, array> all reports by key */
    public static function all(): array
    {
        static $reports = null;
        return $reports ??= [
            'sale-report' => self::report('Sale report', HospitalReports::sales(...), [
                ['serial', 'S.No.', 'number'], ['invoice', 'Invoice'], ['patient', 'ID'], ['name', 'Name'],
                ['doctor_name', "Doctor's Name"], ['phone', 'Contact'], ['address', 'Address'],
                ['happened_at', 'Date', 'date'], ['discount_rate', 'Discount', 'rate'],
                ['taxable', 'Gross Taxable', 'money'], ['gst', 'GST', 'money'],
                ['round_off', 'Round / WaiveOff', 'money'], ['total', 'Net Amount', 'money', true],
                ['paid', 'Paid', 'money', true], ['due', 'Due', 'money', true], ['mode', 'Mode'],
                ['username', 'User'],
            ], ['total_label' => 'Total(Rs)', 'label_key' => 'round_off', 'modes' => Billing::PAYMENT_MODES,
                'note' => 'Paid and Due show the position today, including later payments and returns.']),
            'gst-sale-report' => self::report('GST sale report', HospitalReports::gstSales(...), [
                ['serial', 'S.No.', 'number'], ['name', 'Customer Name'], ['bill_type', 'Bill Type'],
                ['invoice', 'Invoice'], ['happened_at', 'Date', 'date'],
                ['taxable', 'Gross Taxable', 'money', true], ['igst', 'IGST', 'money', true],
                ['sgst', 'SGST', 'money', true], ['cgst', 'CGST', 'money', true],
                ['gst', 'Total GST', 'money', true], ['total', 'Net Amount', 'money', true],
            ], ['total_label' => 'Total(Rs)', 'label_key' => 'happened_at',
                'note' => 'Net Amount is rounded to whole rupees.']),
            'hsn-tax-report' => self::report('HSN wise tax report', HospitalReports::hsnTax(...), [
                ['serial', 'S.No.', 'number'], ['product_name', 'Items Description'], ['invoice', 'Bill No.'],
                ['happened_at', 'Bill Date', 'date'], ['bill_type', 'Bill Type'],
                ['doctor_name', "Doctor's Name"], ['hsn_code', 'HSN'], ['expiry_date', 'Expiry', 'month'],
                ['unit', 'UQC'], ['quantity', 'Quantity', 'number'], ['gst_rate', 'Tax Rate', 'rate'],
                ['taxable', 'Taxable Value', 'money', true], ['igst', 'IGST Tax', 'money', true],
                ['sgst', 'State/UT Tax Amount', 'money', true], ['cgst', 'Central Tax Amount', 'money', true],
                ['gst', 'Total Tax Value', 'money', true], ['amount', 'Total Value', 'money', true],
            ], ['label_key' => 'quantity']),
            'stock-report' => self::report('Stock report (item wise)', HospitalReports::stockItems(...), [
                ['serial', 'S.No.', 'number'], ['name', 'Medicine'], ['unit', 'UOM'], ['vendor', 'Vendor'],
                ['batch_no', 'Batch'], ['hsn_code', 'HSN'], ['expiry_date', 'Expiry', 'month'],
                ['gst_rate', 'Tax Rate', 'rate'], ['sgst_rate', 'SGST', 'rate'], ['cgst_rate', 'CGST', 'rate'],
                ['igst_rate', 'IGST', 'rate'], ['mrp', 'MRP', 'money'], ['quantity', 'Quantity', 'number'],
                ['sale_value', 'Total Sale Value', 'money', true], ['purchase_price', 'Purchase Rate', 'money'],
                ['purchase_value', 'Total Purchase Value', 'money', true], ['loose', 'Loose Tablets', 'number'],
            ], ['uses_dates' => false, 'label_key' => 'quantity',
                'note' => 'Current stock per batch, including expired stock. Total Sale Value is at MRP.']),
            'sales-by-day' => self::report('Sales by day', self::salesBy(10),
                [['period', 'Date', 'date'], ...self::PERIOD], ['chart' => true, 'note' => self::PROFIT_NOTE]),
            'sales-by-month' => self::report('Sales by month', self::salesBy(7),
                [['period', 'Month'], ...self::PERIOD], ['chart' => true, 'note' => self::PROFIT_NOTE]),
            'sales-by-item' => self::report('Sales by item', self::salesByItem(...), [...self::MEDICINE,
                ['quantity', 'Quantity', 'number', true], ['loose', 'Loose tablets', 'number', true],
                ['net_sales', 'Net sales', 'money', true],
                ['gst', 'GST included', 'money', true]]),
            'profit' => self::report('Profit and margin', self::profit(...), [...self::MEDICINE,
                ['quantity', 'Quantity', 'number', true], ['loose', 'Loose tablets', 'number', true],
                ['net_sales', 'Net sales', 'money', true],
                ['cost', 'Cost', 'money', true], ['profit', 'Profit', 'money', true],
                ['margin', 'Margin %', 'percent']], ['note' => self::PROFIT_NOTE]),
            'expiry' => self::report('Expiry', self::expiry(...), [...self::MEDICINE,
                ['batch_no', 'Batch no.'], ['expiry_date', 'Expiry', 'date'], ['status', 'Status'],
                ['quantity', 'Quantity', 'number', true], ['loose', 'Loose tablets', 'number', true],
                ...self::VALUES],
                ['uses_dates' => false, 'note' => 'Batches with stock that are expired or expire within '
                    . self::EXPIRY_DAYS . ' days.']),
            'stock-valuation' => self::report('Stock valuation', self::valuation(...), [...self::MEDICINE,
                ['quantity', 'Quantity', 'number', true], ['loose', 'Loose tablets', 'number', true],
                ['expired', 'Of which expired', 'number', true], ['expired_loose', 'Loose expired', 'number', true],
                ...self::VALUES], ['uses_dates' => false,
                    'note' => 'The values include expired stock not yet written off. '
                        . 'Medicines without a price are not part of the value.']),
            'collection-by-day' => self::collection('day', ['period', 'Date', 'date']),
            'collection-by-week' => self::collection('week', ['period', 'Week']),
            'collection-by-month' => self::collection('month', ['period', 'Month']),
            'payments' => self::report('Payments received', MoneyReports::payments(...), [
                ['happened_at', 'Date', 'date'], ['time', 'Time'], ['bill_no', 'Bill no.'], ['name', 'Customer'],
                ['kind', 'Type'], ['payment_mode', 'Mode'], ['username', 'User'], ['amount', 'Amount', 'money', true],
            ], ['modes' => Payments::MODES, 'note' => 'Every payment and every amount given back, on the day it happened.']),
            'returns' => self::report('Returns', MoneyReports::returns(...), [
                ['happened_at', 'Date', 'date'], ['bill_no', 'Bill no.'], ['name', 'Customer'],
                ['product_name', 'Medicine'], ['batch_no', 'Batch'], ['quantity', 'Quantity'],
                ['refund_mode', 'Money back by'], ['kind', 'Type'], ['reason', 'Reason'], ['username', 'User'],
                ['amount', 'Amount', 'money', true],
            ], ['note' => 'Amounts are exact. The money given back is rounded to whole rupees per return.']),
            'expenses' => self::report('Expenses', MoneyReports::expenses(...), [
                ['happened_at', 'Date', 'date'], ['category', 'Category'], ['description', 'What was bought'],
                ['paid_to', 'Paid to'], ['payment_mode', 'Mode'], ['username', 'User'],
                ['amount', 'Amount', 'money', true],
            ], ['modes' => Payments::MODES]),
            'bank-deposits' => self::report('Bank deposits', MoneyReports::deposits(...), [
                ['happened_at', 'Date', 'date'], ['bank', 'Bank'], ['reference', 'Slip number or note'],
                ['proof', 'Proof'], ['username', 'User'], ['amount', 'Amount', 'money', true],
            ]),
            'purchases' => self::report('Purchases', MoneyReports::purchases(...), [
                ['happened_at', 'Date', 'date'], ['supplier', 'Supplier'], ['invoice_no', 'Invoice no.'],
                ['items', 'Medicines', 'number'], ['username', 'User'], ['total', 'Total', 'money', true],
            ]),
        ];
    }

    private static function collection(string $by, array $period): array
    {
        return self::report("Cash, UPI and card by $by", static fn (Db $db, string $start, string $end): array
            => CashBook::collection($db, $start, $end, $by), [$period, ...self::COLLECTION],
            ['note' => self::COLLECTION_NOTE]);
    }

    private static function report(string $title, \Closure $load, array $columns, array $options = []): array
    {
        $columns = array_map(static fn (array $column): array => [
            'key' => $column[0], 'label' => $column[1], 'kind' => $column[2] ?? 'text',
            'total' => $column[3] ?? false, 'numeric' => in_array($column[2] ?? 'text', self::NUMERIC, true),
        ], $columns);
        return $options + ['title' => $title, 'load' => $load, 'columns' => $columns, 'uses_dates' => true, 'modes' => [],
            'chart' => false, 'note' => '', 'total_label' => 'Total', 'label_key' => $columns[0]['key']];
    }

    public static function hasColumn(array $report, string $key): bool
    {
        return in_array($key, array_column($report['columns'], 'key'), true);
    }

    /** The sum of every column that has one, by column key. */
    public static function totals(array $report, array $rows): array
    {
        $result = [];
        foreach ($report['columns'] as $column) {
            if ($column['total']) {
                $result[$column['key']] = array_sum(array_column($rows, $column['key']));
            }
        }
        if (self::hasColumn($report, 'margin')) {
            $result['margin'] = Units::marginPercent($result['cost'] + $result['profit'], $result['cost']);
        }
        return $result;
    }

    /** Bounds for timestamps: from the start day up to, not including, the day after the end. */
    private static function period(string $start, string $end): array
    {
        return [$start, Clock::addDays($end, 1)];
    }

    /** Groups by day (10 characters of the timestamp) or month (7 characters). */
    private static function salesBy(int $length): \Closure
    {
        return static function (Db $db, string $start, string $end) use ($length): array {
            $bills = array_column($db->all("SELECT SUBSTR(bill_date, 1, $length) AS period, COUNT(*) AS bills "
                . 'FROM bills WHERE bill_date >= ? AND bill_date < ? GROUP BY period',
                self::period($start, $end)), 'bills', 'period');
            $rows = $db->all("
                SELECT SUBSTR(happened_at, 1, $length) AS period,
                       SUM(CASE WHEN is_return THEN 0 ELSE amount END) AS sales,
                       SUM(CASE WHEN is_return THEN -amount ELSE 0 END) AS returns,
                       SUM(amount) AS net_sales, SUM(gst_amount) AS gst, SUM(amount - cost) AS profit
                FROM sales_lines WHERE happened_at >= ? AND happened_at < ?
                GROUP BY period ORDER BY period", self::period($start, $end));
            return array_map(static fn (array $row): array
                => $row + ['bills' => $bills[$row['period']] ?? 0], $rows);
        };
    }

    /** Net sales per medicine, best sellers first. */
    public static function salesByItem(Db $db, string $start, string $end): array
    {
        $rows = $db->all('
            SELECT p.name, p.company, SUM(s.quantity) AS quantity, SUM(s.loose) AS loose, SUM(s.amount) AS net_sales,
                   SUM(s.gst_amount) AS gst, SUM(s.cost) AS cost, SUM(s.amount - s.cost) AS profit
            FROM sales_lines s JOIN batches b ON b.id = s.batch_id
            JOIN products p ON p.id = b.product_id
            WHERE s.happened_at >= ? AND s.happened_at < ?
            GROUP BY p.id ORDER BY SUM(s.packs) DESC, net_sales DESC, p.name', self::period($start, $end));
        // cost + profit leaves out sales whose purchase price is not known.
        return array_map(static fn (array $row): array => $row + ['margin' => Units::marginPercent(
            (int) $row['cost'] + (int) $row['profit'], $row['cost'])], $rows);
    }

    private static function profit(Db $db, string $start, string $end): array
    {
        $rows = self::salesByItem($db, $start, $end);
        usort($rows, static fn (array $a, array $b): int => (int) $b['profit'] <=> (int) $a['profit']);
        return $rows;
    }

    private static function expiry(Db $db): array
    {
        $today = Clock::today();
        $rows = $db->all('
            SELECT p.name, p.company, b.batch_no, b.expiry_date, b.quantity_on_hand AS quantity,
                   b.loose_quantity AS loose, v.cost_value, v.mrp_value
            FROM batches b JOIN products p ON p.id = b.product_id
            JOIN batch_values v ON v.batch_id = b.id
            WHERE (b.quantity_on_hand > 0 OR b.loose_quantity > 0) AND b.expiry_date <= ?
            ORDER BY b.expiry_date, p.name', [Clock::addDays($today, self::EXPIRY_DAYS)]);
        return array_map(static function (array $row) use ($today): array {
            $days = Clock::daysBetween($today, $row['expiry_date']);
            return $row + ['status' => $days < 0 ? 'Expired' : "$days days left"];
        }, $rows);
    }

    private static function valuation(Db $db): array
    {
        return $db->all('
            SELECT p.name, p.company, SUM(b.quantity_on_hand) AS quantity, SUM(b.loose_quantity) AS loose,
                   SUM(CASE WHEN b.expiry_date < ? THEN b.quantity_on_hand ELSE 0 END) AS expired,
                   SUM(CASE WHEN b.expiry_date < ? THEN b.loose_quantity ELSE 0 END) AS expired_loose,
                   SUM(v.cost_value) AS cost_value, SUM(v.mrp_value) AS mrp_value
            FROM batches b JOIN products p ON p.id = b.product_id
            JOIN batch_values v ON v.batch_id = b.id
            WHERE b.quantity_on_hand > 0 OR b.loose_quantity > 0
            GROUP BY p.id ORDER BY p.name, p.company', [Clock::today(), Clock::today()]);
    }

    /** Cost of expired stock that was written off in the period. */
    public static function writeOffCost(Db $db, string $start, string $end): int
    {
        return (int) $db->value('SELECT ROUND(COALESCE(SUM(-l.quantity * b.purchase_price '
            . '- COALESCE(1.0 * l.loose * b.purchase_price / p.units_per_pack, 0)), 0)) FROM stock_ledger l '
            . "JOIN batches b ON b.id = l.batch_id JOIN products p ON p.id = b.product_id WHERE l.movement_type = 'EXPIRY_WRITE_OFF' "
            . 'AND l.created_at >= ? AND l.created_at < ?', self::period($start, $end));
    }

    /** Net sales, profit, and the sales left out of profit for lack of a purchase price. */
    public static function summary(Db $db, string $start, string $end): array
    {
        return $db->row('SELECT COALESCE(SUM(amount), 0) AS net_sales, COALESCE(SUM(amount - cost), 0) AS profit, '
            . 'COALESCE(SUM(CASE WHEN cost IS NULL THEN amount END), 0) AS without_cost '
            . 'FROM sales_lines WHERE happened_at >= ? AND happened_at < ?', self::period($start, $end));
    }

    /** The rows as values for a file, with a line of totals at the end if the report has totals. */
    public static function table(array $report, array $rows): array
    {
        $keys = array_column($report['columns'], 'key');
        $line = static fn (array $row): array => array_map(static fn (string $key): mixed => $row[$key] ?? null, $keys);
        $totals = $rows ? self::totals($report, $rows) : [];
        return ['rows' => array_map($line, $rows), 'total' => $totals ? $line($totals) : null,
            'label_index' => array_search($report['label_key'], $keys, true)];
    }

    private static function csvValue(mixed $value, string $kind): string
    {
        return match (true) {
            $value === null => '',
            $kind === 'money' => Units::rupees($value),
            $kind === 'rate' => Units::formatRate($value) . '%',
            $kind === 'date', $kind === 'month' => substr((string) $value, 0, 10),
            // The quote stops Excel from running the text as a formula.
            $kind === 'text' && preg_match('/^[=+\-@\t]/', (string) $value) === 1 => "'$value",
            default => (string) $value,
        };
    }

    public static function writeCsv(array $report, array $rows, string $file): void
    {
        $table = self::table($report, $rows);
        $kinds = array_column($report['columns'], 'kind');
        $stream = fopen($file, 'wb');
        fwrite($stream, "\xEF\xBB\xBF"); // lets Excel recognise UTF-8
        $put = static fn (array $values) => fputcsv($stream, $values, ',', '"', '', "\r\n");
        $put(array_column($report['columns'], 'label'));
        foreach ($table['rows'] as $row) {
            $put(array_map(self::csvValue(...), $row, $kinds));
        }
        if ($table['total']) {
            $total = array_map(self::csvValue(...), $table['total'], $kinds);
            $total[$table['label_index']] = $report['total_label'];
            $put($total);
        }
        fclose($stream);
    }

    /** Writes the report as .xlsx with the same columns as on the screen. */
    public static function writeExcel(array $report, array $rows, string $file): void
    {
        $table = self::table($report, $rows);
        $writer = new XlsxWriter($report['title'], $report['columns']);
        foreach ($table['rows'] as $row) {
            $writer->add($row);
        }
        if ($table['total']) {
            $writer->add($table['total'], true, $table['label_index'], $report['total_label']);
        }
        $writer->save($file);
    }
}
