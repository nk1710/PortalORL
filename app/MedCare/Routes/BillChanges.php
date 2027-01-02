<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\Billing;
use MedCare\Services\BillRequests;
use MedCare\Services\Pin;
use MedCare\Services\Returns;
use MedCare\Units;
use MedCare\Validation;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Correct, return or cancel a saved bill: staff ask, managers and admins do it or decide. */
final class BillChanges
{
    /** Runs one change and tells the user what happens next. Gives true when it worked. */
    private static function submit(Db $db, int $billId, string $kind, callable $read): bool
    {
        try {
            $input = $read();
            // For an admin, money is given back only with the PIN. A manager has no PIN.
            if (Web::isAdmin() && $kind !== BillRequests::DETAILS) {
                Pin::verify($db, Request::form('admin_pin'));
            }
            $cash = BillRequests::submit($db, Web::actor(), Web::isManager(), $billId, $kind, $input,
                Request::form('reason'));
        } catch (AppError $error) {
            Web::flashErrors($error);
            return false;
        }
        Web::flash(match (true) {
            $cash === null => 'Request sent. A manager or admin has to approve it.',
            $kind === BillRequests::DETAILS => 'Bill corrected.',
            default => ($kind === BillRequests::CANCEL ? 'Bill cancelled' : 'Return saved')
                . ' and stock added back. Money to give back: ₹' . Units::rupees($cash) . '.',
        });
        return true;
    }

    public static function returnItems(Db $db, int $id): Response
    {
        $bill = Billing::get($db, $id);
        $items = Returns::returnableItems($db, $id);
        $isSaved = Request::method() === 'POST' && self::submit($db, $id, BillRequests::RETURN,
            static function () use ($items): array {
                $form = new FormReader();
                $quantities = [];
                foreach ($items as $item) {
                    $quantities[$item['id']] = $form->int("quantity-{$item['id']}", $item['label'], false) ?? 0;
                }
                $form->check();
                return ['quantities' => $quantities, 'refund_mode' => Request::form('refund_mode')];
            });
        return $isSaved ? Web::redirect("/billing/$id")
            : Web::page($db, 'billing/return', 'Return items', ['bill' => $bill, 'items' => $items]);
    }

    /** Two ways to correct a bill: change its details, or cancel it and make a new one. */
    public static function correct(Db $db, int $id): Response
    {
        return Web::page($db, 'billing/correct', 'Correct bill', ['bill' => Billing::get($db, $id)]);
    }

    public static function saveDetails(Db $db, int $id): Response
    {
        $bill = Billing::get($db, $id);
        $isSaved = self::submit($db, $id, BillRequests::DETAILS, static function () use ($bill): array {
            $form = new FormReader();
            $input = [
                'bill_date' => $form->parsed('bill_date', 'Bill date', Validation::date(...)) ?? '',
                'payment_mode' => Request::form('payment_mode') ?: $bill['payment_mode'],
                'bill_type' => $form->choice('bill_type', 'Bill type', Billing::BILL_TYPES),
                'patient_no' => $form->text('patient_no', 'Patient ID', maxLength: 30),
                'doctor_name' => $form->text('doctor_name', 'Doctor name', maxLength: 100),
                'prescription_ref' => $form->text('prescription_ref', 'Prescription reference', maxLength: 100),
            ];
            $form->check();
            return $input;
        });
        return $isSaved ? Web::redirect("/billing/$id")
            : Web::page($db, 'billing/correct', 'Correct bill', ['bill' => $bill]);
    }

    public static function cancel(Db $db, int $id): Response
    {
        $isSaved = self::submit($db, $id, BillRequests::CANCEL,
            static fn (): array => ['refund_mode' => Request::form('refund_mode')]);
        return Web::redirect($isSaved ? "/billing/$id" : "/billing/$id/correct");
    }

    /** All requests of the branch, or for staff their own. */
    public static function requests(Db $db): Response
    {
        return Web::page($db, 'billing/requests', 'Bill requests', [
            'page' => Page::ofQuery($db, BillRequests::search(Web::isManager() ? null : Web::actor()->id)),
            'waiting' => Web::waiting($db)]);
    }

    public static function decide(Db $db, int $id): Response
    {
        $answer = Request::form('answer');
        try {
            if (Request::form('decision') === 'approve') {
                $cash = BillRequests::approve($db, Web::actor(), $id, $answer);
                Web::flash('Request approved and bill changed.'
                    . ($cash ? ' Money to give back: ₹' . Units::rupees($cash) . '.' : ''));
            } else {
                BillRequests::reject($db, Web::actor(), $id, $answer);
                Web::flash('Request rejected. The bill was not changed.');
            }
        } catch (AppError $error) {
            Web::flashErrors($error);
        }
        return Web::redirect('/requests');
    }
}
