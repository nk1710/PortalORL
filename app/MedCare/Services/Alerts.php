<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use Portal\Paths;

/**
 * News that open pages show as a popup, taken from the audit log.
 *
 * An admin sees what everybody else changed in every branch, a manager the new requests
 * and the medicines that staff added, and staff the answers to their own requests.
 */
final class Alerts
{
    private const LIMIT = 10;
    private const ADDRESSES = ['bill' => '/billing/%d', 'bill_request' => '/requests', 'medicine_request' => '/requests/medicines', 'purchase' => '/purchases/%d',
        'product' => '/medicines/%d', 'batch' => '/medicines/%d',
        'expense' => '/expenses', 'bank_deposit' => '/bank-deposits'];
    private const REQUEST_TITLES = ['bill_request REQUEST' => 'New bill request',
        'bill_request APPROVE' => 'Bill request approved', 'bill_request REJECT' => 'Bill request rejected',
        'medicine_request REQUEST' => 'Medicine change to approve',
        'medicine_request APPROVE' => 'Medicine change approved', 'medicine_request REJECT' => 'Medicine change rejected'];

    /** The last entry that each user has seen. It is kept outside the branch data, which a restore replaces. */
    private static function seenDb(): Db
    {
        $db = CentralAdmin::db();
        $db->run('CREATE TABLE IF NOT EXISTS alerts_seen (username TEXT NOT NULL COLLATE NOCASE, branch TEXT NOT NULL, '
            . 'audit_id INTEGER NOT NULL, PRIMARY KEY (username, branch))');
        return $db;
    }

    private static function save(Db $seenDb, string $username, string $branch, int $auditId): void
    {
        $seenDb->run('INSERT OR REPLACE INTO alerts_seen (username, branch, audit_id) VALUES (?, ?, ?)',
            [$username, $branch, $auditId]);
    }

    /** @return array<string, Db> the branches whose news this user gets */
    private static function branches(Db $db, array $user): array
    {
        $result = [Branches::current() => $db];
        if ($user['role'] !== 'ADMIN') {
            return $result;
        }
        foreach (array_keys(Branches::ALL) as $slug) {
            $file = Paths::folder("medcare/$slug") . '/medstore.db';
            if (isset($result[$slug]) || !is_file($file)) {
                continue;
            }
            $other = new Db($file);
            // A branch that nobody opened since an update is brought up to date at its next visit.
            if ($other->version() === Db::latestVersion()) {
                $result[$slug] = $other;
            }
        }
        return $result;
    }

    /** @return array{string, array} condition and parameters */
    private static function filter(array $user): array
    {
        return match ($user['role']) {
            'ADMIN' => ['1 = 1', []],
            'MANAGER' => ["((entity = 'bill_request' AND action = 'REQUEST' AND CAST(entity_id AS INTEGER) IN "
                . "(SELECT id FROM bill_requests WHERE status = 'PENDING')) OR (entity = 'medicine_request' "
                . "AND action = 'REQUEST' AND CAST(entity_id AS INTEGER) IN (SELECT id FROM medicine_requests "
                . "WHERE status = 'PENDING')) OR (entity IN ('product', 'batch') "
                . "AND user_id IN (SELECT id FROM users WHERE role = 'STAFF')))", []],
            default => ["action IN ('APPROVE', 'REJECT') AND ((entity = 'bill_request' AND CAST(entity_id AS INTEGER) IN "
                . "(SELECT id FROM bill_requests WHERE created_by = ?)) OR (entity = 'medicine_request' "
                . 'AND CAST(entity_id AS INTEGER) IN (SELECT id FROM medicine_requests WHERE created_by = ?)))',
                [$user['id'], $user['id']]],
        };
    }

    /** @return array{count: int, items: list<array>, seen: array<string, int>} seen goes back to markSeen() */
    public static function load(Db $db, array $user): array
    {
        $seenDb = self::seenDb();
        $seen = array_column($seenDb->all('SELECT branch, audit_id FROM alerts_seen WHERE username = ?',
            [$user['username']]), 'audit_id', 'branch');
        [$condition, $params] = self::filter($user);
        $count = 0;
        $items = $last = [];
        foreach (self::branches($db, $user) as $slug => $branchDb) {
            $last[$slug] = (int) $branchDb->value('SELECT MAX(id) FROM audit_log');
            // At the first visit, and after a restore, only what happens from now on is news.
            if (!isset($seen[$slug]) || $seen[$slug] > $last[$slug]) {
                self::save($seenDb, $user['username'], $slug, $last[$slug]);
                continue;
            }
            $where = "FROM audit_log WHERE id > ? AND id <= ? AND username <> ? COLLATE NOCASE AND $condition";
            $values = [$seen[$slug], $last[$slug], $user['username'], ...$params];
            $count += (int) $branchDb->value("SELECT COUNT(*) $where", $values);
            $product = "(SELECT product_id FROM batches WHERE entity = 'batch' AND id = CAST(entity_id AS INTEGER))";
            foreach ($branchDb->all("SELECT *, $product AS product_id $where ORDER BY id DESC LIMIT " . self::LIMIT,
                $values) as $entry) {
                $items[] = self::item($entry, $slug);
            }
        }
        usort($items, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        return ['count' => $count, 'items' => array_slice($items, 0, self::LIMIT), 'seen' => $last];
    }

    private static function item(array $entry, string $slug): array
    {
        $address = self::ADDRESSES[$entry['entity']] ?? null;
        return [
            'title' => self::REQUEST_TITLES["{$entry['entity']} {$entry['action']}"] ?? Audit::title($entry),
            'who' => $entry['username'] . ' · ' . Branches::label($slug) . ' · '
                . Clock::displayDatetime($entry['created_at']),
            'text' => mb_strimwidth(implode(', ', Audit::describe($entry)), 0, 220, '…'),
            'reason' => (string) $entry['reason'],
            'url' => $address ? branch_url($slug, sprintf($address,
                (int) ($entry['product_id'] ?? $entry['entity_id']))) : '',
            'at' => $entry['created_at'],
        ];
    }

    /** @param array<string, mixed> $seen branch => last entry that was shown */
    public static function markSeen(Db $db, array $user, array $seen): void
    {
        $seenDb = self::seenDb();
        foreach (array_keys(self::branches($db, $user)) as $slug) {
            if (is_int($seen[$slug] ?? null) && $seen[$slug] >= 0) {
                self::save($seenDb, $user['username'], $slug, $seen[$slug]);
            }
        }
    }
}
