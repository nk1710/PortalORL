<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\ValidationError;

/** Append-only audit log. */
final class Audit
{
    private const LABELS = ['units_per_pack' => 'tablets per strip', 'reorder_level' => 'low stock level',
        'applied_to_stock' => 'also for the stock'];
    private const MEDICINE_TITLES = [
        'product CREATE' => 'Medicine added', 'product UPDATE' => 'Medicine changed',
        'product EXCEL_UPDATE' => 'Medicine changed by Excel import', 'batch SET_EXPIRY' => 'Expiry date added',
        'batch STOCK_ADJUSTMENT' => 'Stock corrected', 'batch BATCH_PRICES' => 'Batch prices changed',
        'batch EXPIRY_WRITE_OFF' => 'Expired stock written off',
    ];

    /** What was done, for people. */
    public static function title(array $entry): string
    {
        return self::MEDICINE_TITLES["{$entry['entity']} {$entry['action']}"]
            ?? ucfirst(strtolower(str_replace('_', ' ', "{$entry['action']} {$entry['entity']}")));
    }

    public static function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new ValidationError('Please enter a reason for this change.');
        }
        if (mb_strlen($reason) > 300) {
            throw new ValidationError('The reason must be at most 300 characters.');
        }
        return $reason;
    }

    /** Writes one entry. Callers must never pass PINs or passwords. */
    public static function record(Db $db, Actor $actor, string $action, string $entity,
                                  int|string|null $entityId = null, ?array $old = null, ?array $new = null,
                                  string $reason = ''): void
    {
        $db->insert('audit_log', [
            'user_id' => $actor->id, 'username' => $actor->username, 'action' => $action, 'entity' => $entity,
            'entity_id' => $entityId === null ? null : (string) $entityId,
            'old_value' => self::json($old), 'new_value' => self::json($new),
            'reason' => $reason, 'created_at' => Clock::timestamp(),
        ]);
    }

    private static function json(?array $values): ?string
    {
        return $values === null ? null : json_encode((object) $values,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** The name of a value for people. */
    public static function label(string $key): string
    {
        return self::LABELS[$key] ?? str_replace('_', ' ', $key);
    }

    /**
     * The values of an entry as in lines().
     *
     * @param string $except a value that is shown elsewhere
     * @return list<string>
     */
    public static function describe(array $entry, string $except = ''): array
    {
        return self::lines(json_decode($entry['old_value'] ?? '{}', true), json_decode($entry['new_value'] ?? '{}', true),
            $except);
    }

    /**
     * Values as lines like "mrp: 10.00 → 12.00". A dash stands for an empty value.
     *
     * @return list<string>
     */
    public static function lines(array $old, array $new, string $except = ''): array
    {
        $text = static fn (mixed $value): string => match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null, $value === '' => '–',
            is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/D', $value) => Clock::displayDate($value),
            default => (string) $value,
        };
        $lines = [];
        foreach ($old + $new as $key => $value) {
            $isChange = array_key_exists($key, $old) && array_key_exists($key, $new);
            $value = array_key_exists($key, $new) ? $new[$key] : $value;
            if ($key === $except || is_array($value) || is_array($old[$key] ?? null)
                    || (!$isChange && ($value === null || $value === ''))) {
                continue;
            }
            $lines[] = self::label((string) $key) . ': '
                . ($isChange ? "{$text($old[$key])} → " : '') . $text($value);
        }
        return $lines;
    }

    /** SQL and parameters for everything that was changed on medicines and their batches. */
    public static function medicineChanges(string $text = ''): array
    {
        $sql = "SELECT a.*, u.role, CASE a.entity WHEN 'product' THEN CAST(a.entity_id AS INTEGER) ELSE b.product_id END "
            . 'AS product_id, COALESCE(p.name, q.name) AS medicine FROM audit_log a LEFT JOIN users u ON u.id = a.user_id '
            . "LEFT JOIN products p ON a.entity = 'product' AND p.id = CAST(a.entity_id AS INTEGER) "
            . "LEFT JOIN batches b ON a.entity = 'batch' AND b.id = CAST(a.entity_id AS INTEGER) "
            . "LEFT JOIN products q ON q.id = b.product_id WHERE a.entity IN ('product', 'batch')";
        $params = [];
        if ($text !== '') {
            $sql .= " AND (a.username LIKE ? ESCAPE '\\' OR COALESCE(p.name, q.name) LIKE ? ESCAPE '\\' "
                . "OR a.new_value LIKE ? ESCAPE '\\')";
            // requested_by is the last value of an entry, so this finds only the user who asked for the change.
            $params = [Db::like($text), Db::like($text), '%"requested\_by":"' . Db::like($text)];
        }
        return ["$sql ORDER BY a.id DESC", $params];
    }

    /** Returns SQL and parameters for the audit log viewer. */
    public static function search(string $text = ''): array
    {
        $sql = 'SELECT * FROM audit_log';
        $params = [];
        if ($text !== '') {
            $columns = ['username', 'action', 'entity', 'old_value', 'new_value', 'reason'];
            $sql .= ' WHERE ' . implode(' OR ', array_map(
                static fn (string $column): string => "$column LIKE ? ESCAPE '\\'", $columns));
            $params = array_fill(0, count($columns), Db::like($text));
        }
        return ["$sql ORDER BY id DESC", $params];
    }
}
