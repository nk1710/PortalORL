<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\ValidationError;

/**
 * Changes of medicines by staff. The medicine stays as it is until a manager or an admin approves them.
 *
 * The data of a request has the keys old and new, with the changed values of a medicine or the expiry date
 * of a batch, and update_batches as in Products::update().
 */
final class MedicineRequests
{
    /**
     * Asks for changes of a medicine. Returns false when nothing differs from the saved values.
     * An MRP that is not known yet can be filled in, but a known one cannot be changed.
     *
     * @param array $data all values, by the keys of Products::BLANK
     */
    public static function askForDetails(Db $db, Actor $actor, int $productId, array $data, string $reason = '',
                                         bool $updateBatches = false): bool
    {
        return $db->transaction(static function () use ($db, $actor, $productId, $data, $reason, $updateBatches): bool {
            $product = Products::get($db, $productId);
            [$old, $new] = Products::changes($product, $data);
            if ($product['mrp'] && array_key_exists('mrp', $new)) {
                throw new ValidationError('Only a manager or an admin can change the MRP.');
            }
            if (!$new) {
                return false;
            }
            Products::check($db, $data, $productId);
            $reason = Products::needsPin($db, $product, $new) ? Audit::requireReason($reason) : '';
            self::ask($db, $actor, $product, null, $old, $new, $reason, $updateBatches);
            return true;
        });
    }

    /** Asks for the missing expiry date of a batch. */
    public static function askForExpiry(Db $db, Actor $actor, int $batchId, string $expiryDate): void
    {
        $db->transaction(static function () use ($db, $actor, $batchId, $expiryDate): void {
            $batch = Stock::getBatch($db, $batchId);
            Stock::checkUndated($batch);
            self::ask($db, $actor, Products::get($db, $batch['product_id']), $batch, ['expiry_date' => null],
                ['expiry_date' => $expiryDate]);
        });
    }

    private static function ask(Db $db, Actor $actor, array $product, ?array $batch, array $old, array $new,
                                string $reason = '', bool $updateBatches = false): void
    {
        // What was asked before is in the form again, because the medicine has not changed yet.
        foreach (self::pendingFor($db, $product['id']) as $request) {
            if ($request['batch_id'] !== ($batch['id'] ?? null)) {
                continue;
            }
            foreach (array_intersect_key($request['data']['new'], $new) as $key => $value) {
                if ($new[$key] !== $value) {
                    throw new ValidationError('Another change of "' . Audit::label($key)
                        . '" is already waiting for approval. It must be decided first.');
                }
                unset($old[$key], $new[$key]);
            }
        }
        if (!$new) {
            throw new ValidationError('This change is already waiting for approval.');
        }
        $data = ['old' => $old, 'new' => $new, 'update_batches' => $updateBatches];
        $id = $db->insert('medicine_requests', ['product_id' => $product['id'], 'batch_id' => $batch['id'] ?? null,
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'reason' => $reason,
            'status' => 'PENDING', 'created_at' => Clock::timestamp(), 'created_by' => $actor->id]);
        Audit::record($db, $actor, 'REQUEST', 'medicine_request', $id, new: ['medicine' => $product['name'],
            'change' => implode('; ', self::describe($data, $batch['batch_no'] ?? null))], reason: $reason);
    }

    /** Carries out a request. A new known price or GST rate needs the admin PIN, as if the decider had typed it. */
    public static function approve(Db $db, Actor $actor, int $id, string $answer = '', string $pin = ''): void
    {
        $needsPin = self::needsPin($db, self::pending($db, $id));
        if ($needsPin) {
            Pin::verify($db, $pin);
        }
        $db->transaction(static function () use ($db, $actor, $id, $answer, $needsPin): void {
            $request = self::pending($db, $id);
            ['old' => $old, 'new' => $new] = $request['data'];
            if ($request['batch_id'] !== null) {
                Stock::setExpiry($db, $actor, $request['batch_id'], $new['expiry_date'], $request['username']);
            } else {
                $product = Products::get($db, $request['product_id']);
                foreach ($old as $key => $value) {
                    if ($product[$key] !== $value && $product[$key] !== $new[$key]) {
                        throw new ValidationError('Somebody changed "' . Audit::label($key)
                            . '" of this medicine after the request. Please reject the request.');
                    }
                }
                Products::save($db, $actor, $product['id'], $new + array_intersect_key($product, Products::BLANK),
                    $needsPin, $request['reason'], $request['data']['update_batches'], $request['username']);
            }
            self::decide($db, $actor, $request, 'APPROVED', $answer);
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
        $db->update('medicine_requests', $request['id'], ['status' => $status, 'decided_at' => Clock::timestamp(),
            'decided_by' => $actor->id, 'answer' => $answer]);
        Audit::record($db, $actor, $status === 'APPROVED' ? 'APPROVE' : 'REJECT', 'medicine_request', $request['id'],
            new: ['medicine' => $request['medicine'],
                'change' => implode('; ', self::describe($request['data'], $request['batch_no'])),
                'requested_by' => $request['username']], reason: $answer);
    }

    private static function pending(Db $db, int $id): array
    {
        $request = $db->row(self::select() . ' WHERE r.id = ?', [$id]) ?? throw new NotFoundError('Request not found.');
        if ($request['status'] !== 'PENDING') {
            throw new ValidationError('This request was already decided.');
        }
        return self::decoded($request);
    }

    /** True when the approval of this request needs the admin PIN. */
    public static function needsPin(Db $db, array $request): bool
    {
        return $request['batch_id'] === null
            && Products::needsPin($db, Products::get($db, $request['product_id']), $request['data']['new']);
    }

    /** @return list<string> what a request changes, one text per line */
    public static function describe(array $data, ?string $batchNo): array
    {
        $lines = Audit::lines(Products::readable($data['old']), Products::readable($data['new']));
        if ($batchNo !== null) {
            array_unshift($lines, "batch no: $batchNo");
        }
        if ($data['update_batches'] && array_intersect_key($data['new'], ['selling_price' => 1, 'purchase_price' => 1])) {
            $lines[] = Audit::label('applied_to_stock') . ': yes';
        }
        return $lines;
    }

    /** @return list<array> the waiting requests of a medicine and its batches */
    public static function pendingFor(Db $db, int $productId): array
    {
        return array_map(self::decoded(...), $db->all(self::select()
            . " WHERE r.product_id = ? AND r.status = 'PENDING' ORDER BY r.id", [$productId]));
    }

    public static function countPending(Db $db): int
    {
        return (int) $db->value("SELECT COUNT(*) FROM medicine_requests WHERE status = 'PENDING'");
    }

    /** Returns SQL and parameters for the list: waiting requests first. $userId limits it to one user. */
    public static function search(?int $userId = null): array
    {
        return [self::select() . ($userId === null ? '' : ' WHERE r.created_by = ?')
            . " ORDER BY r.status = 'PENDING' DESC, r.id DESC", $userId === null ? [] : [$userId]];
    }

    private static function select(): string
    {
        return 'SELECT r.*, p.name AS medicine, p.company, b.batch_no, u.username, d.username AS decided_name '
            . 'FROM medicine_requests r JOIN products p ON p.id = r.product_id LEFT JOIN batches b ON b.id = r.batch_id '
            . 'JOIN users u ON u.id = r.created_by LEFT JOIN users d ON d.id = r.decided_by';
    }

    /** A row of select() with its data as an array. */
    public static function decoded(array $row): array
    {
        return ['data' => json_decode($row['data'], true)] + $row;
    }
}
