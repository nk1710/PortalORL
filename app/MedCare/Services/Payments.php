<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Units;
use MedCare\ValidationError;

/** Money received for bills, and the amounts still due on credit bills. */
final class Payments
{
    public const MODES = ['CASH', 'UPI', 'CARD'];

    /** Returns the paid and due amounts of a bill. */
    public static function balance(Db $db, int $billId): ?array
    {
        return $db->row('SELECT paid, due FROM bill_balances WHERE bill_id = ?', [$billId]);
    }

    /** Records a payment. It can never be more than the amount due. */
    public static function receive(Db $db, Actor $actor, int $billId, int $amount, string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new ValidationError('Payment mode is not valid.');
        }
        $db->transaction(static function () use ($db, $actor, $billId, $amount, $mode): void {
            $balance = self::balance($db, $billId) ?? throw new ValidationError('Bill not found.');
            if ($amount > $balance['due']) {
                throw new ValidationError('Only ₹' . Units::rupees($balance['due']) . ' is due on this bill.');
            }
            $db->insert('payments', ['bill_id' => $billId, 'amount' => $amount, 'payment_mode' => $mode,
                'created_at' => Clock::timestamp(), 'created_by' => $actor->id]);
        });
    }

    public static function forBill(Db $db, int $billId): array
    {
        return $db->all('SELECT p.*, u.username FROM payments p JOIN users u ON u.id = p.created_by '
            . 'WHERE p.bill_id = ? ORDER BY p.id', [$billId]);
    }
}
