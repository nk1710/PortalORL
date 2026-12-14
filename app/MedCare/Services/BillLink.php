<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Units;
use Portal\Request;

/**
 * Links with which a customer opens the PDF of one bill without a login.
 *
 * The signature uses the random token of the bill, so a link cannot be guessed,
 * cannot be changed into the link of another bill, and ends after some days.
 */
final class BillLink
{
    public const DAYS = 30;

    private static function sign(array $bill, int $until): string
    {
        return substr(hash_hmac('sha256', "bill|{$bill['id']}|$until", $bill['request_token']), 0, 32);
    }

    public static function create(array $bill): string
    {
        $until = time() + self::DAYS * 86400;
        return (Request::isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost')
            . url("/b/{$bill['id']}-$until-" . self::sign($bill, $until));
    }

    /** Returns the id of the bill, or ends with "not found". */
    public static function open(Db $db, string $link): int
    {
        [$id, $until, $signature] = explode('-', $link);
        $bill = $db->row('SELECT id, request_token FROM bills WHERE id = ?', [(int) $id]);
        if (!$bill || (int) $until < time() || !hash_equals(self::sign($bill, (int) $until), $signature)) {
            throw new NotFoundError('This link is not valid any more. Please ask the pharmacy for a new one.');
        }
        return $bill['id'];
    }

    /** The text of the WhatsApp message. */
    public static function message(array $bill): string
    {
        return Branches::company() . ', ' . Branches::label() . "\nBill no. {$bill['bill_no']}, total "
            . Units::formatMoney($bill['total']) . "\nDownload your bill (PDF): " . self::create($bill)
            . "\nThank you.";
    }
}
