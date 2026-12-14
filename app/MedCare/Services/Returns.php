<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Units;
use MedCare\ValidationError;

/** Customer returns. Returned items go back to the batch they were sold from. */
final class Returns
{
    /** Bill items with what was already returned and refunded. */
    public static function returnableItems(Db $db, int $billId): array
    {
        return Billing::withLabels($db->all('SELECT i.*, t.batch_no, t.expiry_date, COALESCE(SUM(r.quantity), 0) AS returned, '
            . 'COALESCE(SUM(r.amount), 0) AS refunded, COALESCE(SUM(r.taxable_amount), 0) AS refunded_taxable '
            . 'FROM bill_items i JOIN batches t ON t.id = i.batch_id '
            . 'LEFT JOIN return_items r ON r.bill_item_id = i.id '
            . 'WHERE i.bill_id = ? GROUP BY i.id ORDER BY i.id', [$billId]));
    }

    public static function forBill(Db $db, int $billId): array
    {
        return $db->all('SELECT r.*, i.product_name, i.pack_units, t.batch_no, ri.quantity, ri.amount FROM returns r '
            . 'JOIN return_items ri ON ri.return_id = r.id JOIN bill_items i ON i.id = ri.bill_item_id '
            . 'JOIN batches t ON t.id = i.batch_id WHERE r.bill_id = ? ORDER BY ri.id', [$billId]);
    }

    /**
     * What a printed bill says about its returns. The reason is not for the customer and is left out.
     *
     * @param array $items items of the bill
     * @param array $lines result of forBill()
     * @return array{status: string, lines: list<array>, totals: list<array{string, int}>} amounts in paise
     */
    public static function summary(array $bill, array $items, array $lines): array
    {
        if (!$lines) {
            return ['status' => $bill['cancelled_at'] ? 'CANCELLED' : '', 'lines' => [], 'totals' => []];
        }
        $isAll = array_sum(array_column($lines, 'quantity')) === array_sum(array_column($items, 'quantity'));
        // A return of several medicines has several lines, but its refund counts once.
        $returns = array_column($lines, null, 'id');
        $refund = array_sum(array_column($returns, 'refund_total'));
        $isRounded = $refund !== array_sum(array_column($lines, 'amount'));
        $totals = [['Returned' . ($isRounded ? ' (rounded)' : ''), -$refund],
            ['Bill total after return', $bill['total'] - $refund]];
        $moneyBack = [];
        foreach ($returns as $return) {
            $moneyBack[$return['refund_mode']] = ($moneyBack[$return['refund_mode']] ?? 0) + $return['cash_refund'];
        }
        foreach (array_filter($moneyBack) as $mode => $amount) {
            $totals[] = ["Money given back by $mode", $amount];
        }
        return [
            'status' => $bill['cancelled_at'] ? 'CANCELLED' : ($isAll ? 'RETURNED' : 'PARTLY RETURNED'),
            'lines' => array_map(static fn (array $line): array => $line
                + ['label' => $line['product_name'] . ($line['pack_units'] > 1 ? ' (loose)' : '')], $lines),
            'totals' => $totals,
        ];
    }

    /**
     * Rounds the refund like the bill, so full returns add up to the bill total.
     * Bills made before rounding was introduced can have paise; they stay exact.
     */
    private static function refund(array $bill, array $items, int $lineTotal): int
    {
        if ($bill['total'] % 100) {
            return $lineTotal;
        }
        $earlier = array_sum(array_column($items, 'refunded'));
        return Units::roundToRupee($earlier + $lineTotal) - Units::roundToRupee($earlier);
    }

    /**
     * Takes items back and returns the amount of money to give to the customer.
     *
     * @param array<int, int> $quantities bill item id => returned quantity
     */
    public static function record(Db $db, Actor $actor, int $billId, array $quantities, string $pin,
                                  string $reason): int
    {
        $reason = Audit::requireReason($reason);
        $quantities = array_filter($quantities);
        if (!$quantities) {
            throw new ValidationError('Please enter a quantity for at least one item.');
        }
        Pin::verify($db, $pin);
        return self::save($db, $actor, $billId, $quantities, $reason);
    }

    /** The item of a bill after checking that this quantity can still be returned. */
    public static function checkedItem(array $items, int $itemId, int $quantity): array
    {
        $item = $items[$itemId] ?? throw new ValidationError('An item does not belong to this bill.');
        $left = $item['quantity'] - $item['returned'];
        if ($quantity < 1 || $quantity > $left) {
            throw new ValidationError("{$item['label']}, batch {$item['batch_no']}: at most $left can be returned.");
        }
        return $item;
    }

    /**
     * Does what record() describes. The caller has checked that the user may do it.
     *
     * @param string $mode how the money is given back
     */
    public static function save(Db $db, Actor $actor, int $billId, array $quantities, string $reason,
                                string $mode = 'CASH', bool $isCancel = false): int
    {
        return $db->transaction(static function () use ($db, $actor, $billId, $quantities, $reason, $mode, $isCancel): int {
            $bill = Billing::get($db, $billId);
            $items = array_column(self::returnableItems($db, $billId), null, 'id');
            $returnId = $db->insert('returns', ['bill_id' => $billId, 'refund_total' => 0, 'reason' => $reason,
                'refund_mode' => $mode, 'is_cancel' => (int) $isCancel, 'created_at' => Clock::timestamp(),
                'created_by' => $actor->id]);
            $lineTotal = 0;
            $names = [];
            foreach ($quantities as $itemId => $quantity) {
                $item = self::checkedItem($items, $itemId, $quantity);
                // Refund up to the share of all returned units, so that several partial
                // returns add up exactly to the amount that was paid.
                $returned = $item['returned'] + $quantity;
                $amount = Units::divideHalfUp($item['amount'] * $returned, $item['quantity']) - $item['refunded'];
                $taxable = Units::divideHalfUp($item['taxable_amount'] * $returned, $item['quantity'])
                    - $item['refunded_taxable'];
                $lineTotal += $amount;
                $db->insert('return_items', ['return_id' => $returnId, 'bill_item_id' => $itemId,
                    'quantity' => $quantity, 'taxable_amount' => $taxable, 'gst_amount' => $amount - $taxable,
                    'amount' => $amount]);
                $isLoose = $item['pack_units'] > 1;
                Stock::move($db, $actor, $item['batch_id'], 'RETURN', $isLoose ? 0 : $quantity,
                    "Return for bill {$bill['bill_no']}", $isLoose ? $quantity : 0);
                $names[] = "{$item['label']} × $quantity";
            }
            $refund = self::refund($bill, $items, $lineTotal);
            // On an unpaid credit bill the refund first reduces the amount due.
            $cash = max(0, $refund - Payments::balance($db, $billId)['due']);
            $db->update('returns', $returnId, ['refund_total' => $refund, 'cash_refund' => $cash]);
            Audit::record($db, $actor, $isCancel ? 'CANCEL' : 'RETURN', 'bill', $billId, new: [
                'bill_no' => $bill['bill_no'], 'refund' => Units::rupees($refund),
                'money_back' => Units::rupees($cash), 'mode' => $mode, 'items' => implode('; ', $names),
            ], reason: $reason);
            return $cash;
        });
    }
}
