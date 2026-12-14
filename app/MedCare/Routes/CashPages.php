<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\CashBook;
use MedCare\Services\Payments;
use MedCare\Validation;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Expenses of the shop and cash taken to the bank. */
final class CashPages
{
    public static function expenses(Db $db): Response
    {
        return self::entries($db, CashBook::EXPENSES, '/expenses', 'Expenses', 'Expense saved.',
            static fn (FormReader $form): array => [
                'entry_date' => $form->parsed('entry_date', 'Date', Validation::date(...)),
                'category' => $form->choice('category', 'Category', CashBook::CATEGORIES),
                'description' => $form->text('description', 'What was bought', true),
                'paid_to' => $form->text('paid_to', 'Paid to', maxLength: 100),
                'payment_mode' => $form->choice('payment_mode', 'Payment mode', Payments::MODES),
                'amount' => $form->money('amount', 'Amount'),
            ]);
    }

    public static function deposits(Db $db): Response
    {
        return self::entries($db, CashBook::DEPOSITS, '/bank-deposits', 'Bank deposits', 'Bank deposit saved.',
            static fn (FormReader $form): array => [
                'entry_date' => $form->parsed('entry_date', 'Date', Validation::date(...)),
                'bank' => $form->text('bank', 'Bank', maxLength: 100),
                'reference' => $form->text('reference', 'Slip number or note'),
                'amount' => $form->money('amount', 'Amount'),
            ]);
    }

    /** The list with the form above it. */
    private static function entries(Db $db, string $table, string $address, string $title, string $message,
                                    callable $read): Response
    {
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $values = $read($form);
                $form->check();
                CashBook::add($db, Web::actor(), $table, $values, CashBook::receiveProof());
                Web::flash($message);
                return Web::redirect($address);
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'cash/' . trim($address, '/'), $title,
            ['page' => Page::ofQuery($db, CashBook::search($table))]);
    }

    private static function cancel(Db $db, string $table, int $id, string $address): Response
    {
        return Web::run(static fn () => CashBook::cancel($db, Web::actor(), $table, $id, Request::form('reason')),
            'Entry cancelled.', $address);
    }

    public static function cancelExpense(Db $db, int $id): Response
    {
        return self::cancel($db, CashBook::EXPENSES, $id, '/expenses');
    }

    public static function cancelDeposit(Db $db, int $id): Response
    {
        return self::cancel($db, CashBook::DEPOSITS, $id, '/bank-deposits');
    }

    public static function expenseProof(Db $db, int $id): Response
    {
        return Response::inline(...CashBook::proof($db, CashBook::EXPENSES, $id));
    }

    public static function depositProof(Db $db, int $id): Response
    {
        return Response::inline(...CashBook::proof($db, CashBook::DEPOSITS, $id));
    }
}
