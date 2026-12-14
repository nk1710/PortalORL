<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Actor;
use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Units;
use MedCare\Upload;
use MedCare\ValidationError;
use Portal\Paths;

/** Expenses of the shop, cash taken to the bank, and how much money came in by cash, UPI and card. */
final class CashBook
{
    public const EXPENSES = 'expenses';
    public const DEPOSITS = 'bank_deposits';
    public const CATEGORIES = ['Medicine purchase', 'Shop supplies', 'Electricity and rent', 'Transport',
        'Staff', 'Repair', 'Food and tea', 'Other'];
    private const NAMES = [self::EXPENSES => 'expense', self::DEPOSITS => 'bank_deposit'];
    private const MAX_PROOF_MEGABYTES = 8;
    /** Type of a proof => how its file begins and how it is sent */
    private const PROOF_TYPES = [
        'jpg' => ["/^\xFF\xD8\xFF/", 'image/jpeg'],
        'png' => ["/^\x89PNG\r\n/", 'image/png'],
        'webp' => ['/^RIFF....WEBP/s', 'image/webp'],
        'pdf' => ['/^%PDF-/', 'application/pdf'],
    ];
    /** Period => SQL for a date column. A week starts on Monday. */
    private const PERIODS = [
        'day' => 'SUBSTR(%s, 1, 10)',
        'week' => "DATE(SUBSTR(%s, 1, 10), 'weekday 0', '-6 days')",
        'month' => 'SUBSTR(%s, 1, 7)',
        'all' => "''",
    ];

    /** Saves an expense or a deposit with its optional proof. */
    public static function add(Db $db, Actor $actor, string $table, array $values, ?Upload $proof = null): int
    {
        if ($values['entry_date'] > Clock::today()) {
            throw new ValidationError('The date must not be in the future.');
        }
        $name = $proof ? self::saveProof($proof) : '';
        try {
            return $db->transaction(static function () use ($db, $actor, $table, $values, $name): int {
                $id = $db->insert($table, $values + ['proof' => $name, 'created_at' => Clock::timestamp(),
                    'created_by' => $actor->id]);
                Audit::record($db, $actor, 'CREATE', self::NAMES[$table], $id,
                    new: ['amount' => Units::rupees($values['amount'])] + $values + ['proof' => $name !== '']);
                return $id;
            });
        } catch (\Throwable $error) {
            if ($name !== '') {
                @unlink(self::proofFolder() . "/$name");
            }
            throw $error;
        }
    }

    /** Takes a wrong entry out of all totals. It stays visible in the list. */
    public static function cancel(Db $db, Actor $actor, string $table, int $id, string $reason): void
    {
        $reason = Audit::requireReason($reason);
        $db->transaction(static function () use ($db, $actor, $table, $id, $reason): void {
            $entry = self::get($db, $table, $id);
            if ($entry['cancelled_at']) {
                throw new ValidationError('This entry is already cancelled.');
            }
            $db->update($table, $id, ['cancelled_at' => Clock::timestamp(), 'cancelled_by' => $actor->id,
                'cancel_reason' => $reason]);
            Audit::record($db, $actor, 'CANCEL', self::NAMES[$table], $id,
                ['entry_date' => $entry['entry_date'], 'amount' => Units::rupees($entry['amount'])], reason: $reason);
        });
    }

    private static function get(Db $db, string $table, int $id): array
    {
        return $db->row("SELECT * FROM $table WHERE id = ?", [$id]) ?? throw new NotFoundError('Entry not found.');
    }

    /** Returns SQL and parameters for the list. */
    public static function search(string $table): array
    {
        return ["SELECT e.*, u.username, c.username AS cancelled_name FROM $table e "
            . 'JOIN users u ON u.id = e.created_by LEFT JOIN users c ON c.id = e.cancelled_by '
            . 'ORDER BY e.entry_date DESC, e.id DESC', []];
    }

    // --- Proofs ----------------------------------------------------------------------

    private static function proofFolder(): string
    {
        return Paths::folder('medcare/' . Branches::current() . '/proofs');
    }

    /** The proof of the submitted form, or null when there is none. */
    public static function receiveProof(): ?Upload
    {
        return Upload::isSent('proof') ? Upload::receive('proof', self::MAX_PROOF_MEGABYTES) : null;
    }

    /** Type of a proof by the first bytes of the file, because its name can be wrong. */
    public static function proofType(string $start): ?string
    {
        foreach (self::PROOF_TYPES as $type => [$pattern]) {
            if (preg_match($pattern, $start)) {
                return $type;
            }
        }
        return null;
    }

    private static function saveProof(Upload $upload): string
    {
        $type = self::proofType($upload->firstBytes(16))
            ?? throw new ValidationError('The proof must be a photo (JPG, PNG, WEBP) or a PDF.');
        $name = bin2hex(random_bytes(16)) . ".$type";
        $upload->moveTo(self::proofFolder() . "/$name");
        return $name;
    }

    /** @return array{string, string} file and content type */
    public static function proof(Db $db, string $table, int $id): array
    {
        $name = self::get($db, $table, $id)['proof'];
        $file = self::proofFolder() . "/$name";
        if ($name === '' || !is_file($file)) {
            throw new NotFoundError('There is no proof file for this entry.');
        }
        return [$file, self::PROOF_TYPES[pathinfo($name, PATHINFO_EXTENSION)][1]];
    }

    // --- Totals ----------------------------------------------------------------------

    /**
     * Money received by mode after refunds, cash expenses and cash taken to the bank.
     *
     * @param string $by day, week, month or all
     * @return list<array> one row per period that has any entry
     */
    public static function collection(Db $db, string $start, string $end, string $by): array
    {
        $period = static fn (string $column): string => sprintf(self::PERIODS[$by], $column);
        $range = [$start, Clock::addDays($end, 1)];
        $rows = $db->all('
            SELECT period, SUM(cash) AS cash, SUM(upi) AS upi, SUM(card) AS card, SUM(cash + upi + card) AS total,
                   SUM(refunds) AS refunds, SUM(expenses) AS expenses, SUM(deposited) AS deposited,
                   SUM(cash - expenses - deposited) AS cash_left
            FROM (
                SELECT ' . $period('happened_at') . " AS period,
                       CASE WHEN payment_mode = 'CASH' THEN amount ELSE 0 END AS cash,
                       CASE WHEN payment_mode = 'UPI' THEN amount ELSE 0 END AS upi,
                       CASE WHEN payment_mode = 'CARD' THEN amount ELSE 0 END AS card,
                       CASE WHEN amount < 0 THEN -amount ELSE 0 END AS refunds, 0 AS expenses, 0 AS deposited
                FROM money_lines WHERE happened_at >= ? AND happened_at < ?
                UNION ALL
                SELECT " . $period('entry_date') . ", 0, 0, 0, 0, amount, 0 FROM expenses
                WHERE payment_mode = 'CASH' AND cancelled_at IS NULL AND entry_date >= ? AND entry_date < ?
                UNION ALL
                SELECT " . $period('entry_date') . ', 0, 0, 0, 0, 0, amount FROM bank_deposits
                WHERE cancelled_at IS NULL AND entry_date >= ? AND entry_date < ?
            ) GROUP BY period ORDER BY period', [...$range, ...$range, ...$range]);
        if ($by === 'week') {
            foreach ($rows as $index => $row) {
                $rows[$index]['period'] = Clock::displayDate($row['period']) . ' to '
                    . Clock::displayDate(Clock::addDays($row['period'], 6));
            }
        }
        return $rows;
    }

    /** Today, this week and this month for the start page. */
    public static function overview(Db $db): array
    {
        $today = Clock::today();
        $monday = Clock::addDays($today, 1 - (int) (new \DateTimeImmutable($today))->format('N'));
        $empty = array_fill_keys(['cash', 'upi', 'card', 'total', 'expenses', 'deposited', 'cash_left'], 0);
        return array_map(static fn (string $start): array => self::collection($db, $start, $today, 'all')[0] ?? $empty,
            ['Today' => $today, 'This week' => $monday, 'This month' => substr($today, 0, 8) . '01']);
    }
}
