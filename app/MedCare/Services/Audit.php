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
