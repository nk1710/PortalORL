<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\ValidationError;

/**
 * Corrections, returns and cancellations of saved bills.
 *
 * Staff send a request and a manager or an admin decides. What a manager or an
 * admin enters is done at once. Both ways use the same code and leave a record.
 */
final class BillRequests
{
    public const DETAILS = 'DETAILS';
    public const RETURN = 'RETURN';
    public const CANCEL = 'CANCEL';
    public const KINDS = [self::DETAILS => 'Correct details', self::RETURN => 'Return medicines',
        self::CANCEL => 'Cancel bill'];
    /** Details of a bill that can be corrected. Medicines and amounts never change; such a bill is cancelled. */
    public const FIELDS = ['payment_mode' => 'Payment mode', 'bill_type' => 'Bill type', 'patient_no' => 'Patient ID',
        'doctor_name' => 'Doctor', 'prescription_ref' => 'Prescription'];

    /**
     * Saves a request, and carries it out at once when $isApproved.
     *
     * @param array $input DETAILS: values by the keys of FIELDS. RETURN: quantities and refund_mode.
     *     CANCEL: refund_mode
     * @return int|null money to give back, or null when a manager has to decide first
     */
    public static function submit(Db $db, Actor $actor, bool $isApproved, int $billId, string $kind, array $input,
                                  string $reason): ?int
    {
        $reason = Audit::requireReason($reason);
        return $db->transaction(static function () use ($db, $actor, $isApproved, $billId, $kind, $input, $reason): ?int {
            $bill = self::openBill($db, $billId);
            if (self::pendingFor($db, $billId)) {
                throw new ValidationError('A request for this bill is already waiting. It must be decided first.');
            }
            $data = match ($kind) {
                self::DETAILS => self::details($bill, $input),
                self::RETURN => self::returned($db, $billId, $input['quantities'])
                    + ['refund_mode' => self::refundMode($input)],
                self::CANCEL => self::everythingLeft($db, $billId) + ['refund_mode' => self::refundMode($input)],
                default => throw new \LogicException("Unknown kind $kind"),
            };
            $now = Clock::timestamp();
            $id = $db->insert('bill_requests', ['bill_id' => $billId, 'kind' => $kind,
                'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'reason' => $reason,
                'status' => $isApproved ? 'APPROVED' : 'PENDING', 'created_at' => $now, 'created_by' => $actor->id,
                'decided_at' => $isApproved ? $now : null, 'decided_by' => $isApproved ? $actor->id : null]);
            if ($isApproved) {
                return self::apply($db, $actor, $bill, $kind, $data, $reason);
            }
            Audit::record($db, $actor, 'REQUEST', 'bill_request', $id, new: ['bill_no' => $bill['bill_no'],
                'request' => self::KINDS[$kind], 'change' => implode('; ', self::describe($kind, $data))],
                reason: $reason);
            return null;
        });
    }

    /** @return int money to give back */
    public static function approve(Db $db, Actor $actor, int $id, string $answer = ''): int
    {
        return $db->transaction(static function () use ($db, $actor, $id, $answer): int {
            $request = self::pending($db, $id);
            $cash = self::apply($db, $actor, self::openBill($db, $request['bill_id']), $request['kind'],
                json_decode($request['data'], true), $request['reason']);
            self::decide($db, $actor, $request, 'APPROVED', $answer);
            return $cash;
        });
    }

    public static function reject(Db $db, Actor $actor, int $id, string $answer): void
    {
        $answer = Audit::requireReason($answer);
        $db->transaction(static function () use ($db, $actor, $id, $answer): void {
            self::decide($db, $actor, self::pending($db, $id), 'REJECTED', $answer);
        });
    }

    private static function decide(Db $db, Actor $actor, array $request, string $status, string $answer): void
    {
        $answer = mb_substr(trim($answer), 0, 300);
        $db->update('bill_requests', $request['id'], ['status' => $status, 'decided_at' => Clock::timestamp(),
            'decided_by' => $actor->id, 'answer' => $answer]);
        Audit::record($db, $actor, $status === 'APPROVED' ? 'APPROVE' : 'REJECT', 'bill_request', $request['id'],
            new: ['bill_no' => $request['bill_no'], 'request' => self::KINDS[$request['kind']],
                'requested_by' => $request['username']], reason: $answer);
    }

    private static function pending(Db $db, int $id): array
    {
        $request = $db->row('SELECT r.*, b.bill_no, u.username FROM bill_requests r JOIN bills b ON b.id = r.bill_id '
            . 'JOIN users u ON u.id = r.created_by WHERE r.id = ?', [$id]) ?? throw new NotFoundError('Request not found.');
        if ($request['status'] !== 'PENDING') {
            throw new ValidationError('This request was already decided.');
        }
        return $request;
    }

    private static function openBill(Db $db, int $billId): array
    {
        $bill = Billing::get($db, $billId);
        if ($bill['cancelled_at']) {
            throw new ValidationError('This bill is cancelled. It cannot be changed any more.');
        }
        return $bill;
    }

    private static function refundMode(array $input): string
    {
        return in_array($input['refund_mode'], Payments::MODES, true) ? $input['refund_mode']
            : throw new ValidationError('Please choose how the money is given back.');
    }

    /** The details that differ from the saved bill. */
    private static function details(array $bill, array $input): array
    {
        $new = array_filter(array_intersect_key($input, self::FIELDS),
            static fn (string $value, string $key): bool => $value !== $bill[$key], ARRAY_FILTER_USE_BOTH);
        if (!$new) {
            throw new ValidationError('Nothing was changed.');
        }
        $after = $new + $bill;
        if (isset($new['payment_mode']) && ($bill['payment_mode'] === Billing::CREDIT
                || !in_array($new['payment_mode'], Payments::MODES, true))) {
            throw new ValidationError('Only CASH, UPI and CARD can be changed into each other. '
                . 'Otherwise cancel the bill and make a new one.');
        }
        if (!in_array($after['bill_type'], Billing::BILL_TYPES, true)) {
            throw new ValidationError('Bill type is not valid.');
        }
        if ($after['patient_no'] !== '' && $after['bill_type'] === '') {
            throw new ValidationError('Please choose OPD, IPD or Day Care for the patient ID.');
        }
        foreach (['doctor_name', 'prescription_ref'] as $key) {
            if ($after[$key] === '' && $bill[$key] !== '') {
                throw new ValidationError(self::FIELDS[$key] . ' can be corrected, but not removed.');
            }
        }
        return ['old' => array_intersect_key($bill, $new), 'new' => $new];
    }

    /** @param array<int, int> $quantities bill item id => returned quantity */
    private static function returned(Db $db, int $billId, array $quantities): array
    {
        $quantities = array_filter($quantities);
        if (!$quantities) {
            throw new ValidationError('Please enter a quantity for at least one item.');
        }
        $items = array_column(Returns::returnableItems($db, $billId), null, 'id');
        $names = [];
        foreach ($quantities as $itemId => $quantity) {
            $names[] = Returns::checkedItem($items, $itemId, $quantity)['label'] . " × $quantity";
        }
        return ['quantities' => $quantities, 'items' => $names];
    }

    private static function everythingLeft(Db $db, int $billId): array
    {
        $left = [];
        foreach (Returns::returnableItems($db, $billId) as $item) {
            $left[$item['id']] = $item['quantity'] - $item['returned'];
        }
        if (!array_filter($left)) {
            throw new ValidationError('Everything on this bill was already returned.');
        }
        return self::returned($db, $billId, $left);
    }

    private static function apply(Db $db, Actor $actor, array $bill, string $kind, array $data, string $reason): int
    {
        if ($kind === self::DETAILS) {
            if (array_diff_assoc($data['old'], $bill)) {
                throw new ValidationError('The bill was changed meanwhile. Please reject this request and make a new one.');
            }
            $db->update('bills', $bill['id'], $data['new']);
            if (isset($data['new']['payment_mode'])) {
                $db->run('UPDATE payments SET payment_mode = ? WHERE bill_id = ?',
                    [$data['new']['payment_mode'], $bill['id']]);
            }
            Audit::record($db, $actor, 'UPDATE', 'bill', $bill['id'], ['bill_no' => $bill['bill_no']] + $data['old'],
                $data['new'], $reason);
            return 0;
        }
        $isCancel = $kind === self::CANCEL;
        // Less can be left than at the time of the request.
        $quantities = $isCancel ? self::everythingLeft($db, $bill['id'])['quantities'] : $data['quantities'];
        $cash = Returns::save($db, $actor, $bill['id'], $quantities, $reason, $data['refund_mode'], $isCancel);
        if ($isCancel) {
            $db->update('bills', $bill['id'], ['cancelled_at' => Clock::timestamp()]);
        }
        return $cash;
    }

    /** @return list<string> what a request changes, one text per line */
    public static function describe(string $kind, array $data): array
    {
        if ($kind === self::DETAILS) {
            return array_map(static fn (string $key): string => self::FIELDS[$key] . ': '
                . ($data['old'][$key] ?: 'empty') . ' → ' . ($data['new'][$key] ?: 'empty'), array_keys($data['new']));
        }
        return [...$data['items'], "Money back by {$data['refund_mode']}"];
    }

    public static function pendingFor(Db $db, int $billId): ?array
    {
        return $db->row('SELECT r.*, u.username FROM bill_requests r JOIN users u ON u.id = r.created_by '
            . "WHERE r.bill_id = ? AND r.status = 'PENDING'", [$billId]);
    }

    public static function countPending(Db $db): int
    {
        return (int) $db->value("SELECT COUNT(*) FROM bill_requests WHERE status = 'PENDING'");
    }

    /** Returns SQL and parameters for the list: waiting requests first. $userId limits it to one user. */
    public static function search(?int $userId = null): array
    {
        return ['SELECT r.*, b.bill_no, b.bill_date, b.total, b.payment_mode, u.username, d.username AS decided_name '
            . 'FROM bill_requests r JOIN bills b ON b.id = r.bill_id JOIN users u ON u.id = r.created_by '
            . 'LEFT JOIN users d ON d.id = r.decided_by' . ($userId === null ? '' : ' WHERE r.created_by = ?')
            . " ORDER BY r.status = 'PENDING' DESC, r.id DESC", $userId === null ? [] : [$userId]];
    }
}
