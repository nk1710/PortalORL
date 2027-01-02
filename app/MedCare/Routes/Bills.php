<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Clock;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\BillDocument;
use MedCare\Services\Billing;
use MedCare\Services\BillLink;
use MedCare\Services\BillRequests;
use MedCare\Services\Payments;
use MedCare\Services\Returns;
use MedCare\Services\Settings;
use MedCare\SimilarCustomerWarning;
use MedCare\Store;
use MedCare\Units;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Create, find and print bills. */
final class Bills
{
    public static function index(Db $db): Response
    {
        $text = Web::searchText();
        $dueOnly = Request::query('view') === 'due';
        return Web::page($db, 'billing/index', 'Bills', [
            'page' => Page::ofQuery($db, Billing::search($text, dueOnly: $dueOnly)),
            'text' => $text, 'due_only' => $dueOnly,
        ]);
    }

    public static function create(Db $db): Response
    {
        $copy = (int) Request::query('copy');
        return Web::page($db, 'billing/new', 'New bill', ['token' => bin2hex(random_bytes(16)),
            'can_change_discount' => self::canChangeDiscount($db), 'copy' => $copy ? self::copy($db, $copy) : null]);
    }

    private static function canChangeDiscount(Db $db): bool
    {
        return Web::isAdmin() || Settings::get($db, 'discount_editable');
    }

    /** What a cancelled bill contained, to start the corrected bill with. */
    private static function copy(Db $db, int $id): array
    {
        $bill = Billing::get($db, $id);
        $lines = [];
        foreach ($db->all('SELECT t.product_id, i.quantity, i.pack_units FROM bill_items i '
            . 'JOIN batches t ON t.id = i.batch_id WHERE i.bill_id = ? ORDER BY i.id', [$id]) as $item) {
            $lines[$item['product_id']] ??= ['strips' => 0, 'tablets' => 0];
            $lines[$item['product_id']][$item['pack_units'] > 1 ? 'tablets' : 'strips'] += $item['quantity'];
        }
        $result = [];
        foreach ($lines as $productId => $line) {
            $product = Medicines::forPicker($db, $productId);
            if ($product) {
                $result[] = ['product' => $product] + $line;
            }
        }
        return ['bill_no' => $bill['bill_no'], 'lines' => $result, 'customer' => $bill['customer_id']
                ? ['id' => $bill['customer_id'], 'name' => $bill['customer_name'], 'phone' => $bill['customer_phone']] : null,
            'fields' => array_intersect_key($bill, ['bill_type' => 1, 'patient_no' => 1, 'doctor_name' => 1,
                'prescription_ref' => 1, 'payment_mode' => 1])];
    }

    /** Reads the medicines and the discount, which quote() and save() share. */
    private static function readCart(Db $db, array $data): array
    {
        $form = new FormReader($data);
        $lines = [];
        foreach (Web::jsonLines($data) as $item) {
            $line = new FormReader($item);
            $lines[] = ['product_id' => $line->int('product_id', 'Medicine', minimum: 1),
                'quantity' => $line->int('quantity', 'Strips', false) ?? 0,
                'loose' => $line->int('loose', 'Tablets', false) ?? 0,
                'units_per_pack' => $line->int('units_per_pack', 'Tablets in 1 strip', false, 1)];
            array_push($form->errors, ...$line->errors);
        }
        $discount = $form->choice('discount_type', 'Discount type', ['amount', 'percent']) === 'percent'
            ? ['rate' => $form->rate('discount', 'Discount', false) ?? 0]
            : ['amount' => $form->money('discount', 'Discount', false, true) ?? 0];
        if (!self::canChangeDiscount($db)) {
            // The admin decides the discount, whatever the browser sends.
            $discount = ['rate' => Settings::get($db, 'bill_discount_rate')];
        }
        $form->check();
        return [$lines, $discount];
    }

    /** Calculates totals for the billing screen without saving. */
    public static function quote(Db $db): Response
    {
        try {
            $draft = Billing::draft($db, ...self::readCart($db, Web::json()));
        } catch (AppError $error) {
            return Response::json(['errors' => $error->errors], 400);
        }
        $items = array_map(static fn (array $item): array => [
            'product_id' => $item['product_id'], 'batch_no' => $item['batch_no'],
            'expiry_date' => Clock::displayDate($item['expiry_date']), 'quantity' => $item['quantity'],
            'is_loose' => $item['pack_units'] > 1, 'amount' => Units::rupees(Billing::gross($item)),
        ], $draft['items']);
        $result = ['items' => $items, 'needs_prescription' => (bool) $draft['needs_prescription']];
        foreach (['subtotal', 'discount', 'gst_total', 'round_off', 'total'] as $key) {
            $result[$key] = Units::rupees($draft[$key]);
        }
        return Response::json($result);
    }

    /** The id of a customer, the data of a new one, or null for a walk-in sale. */
    private static function readCustomer(array $data): int|array|null
    {
        $customer = $data['customer'] ?? null;
        if ($customer === null) {
            return null;
        }
        if (!is_array($customer)) {
            throw new ValidationError('The customer is not valid.');
        }
        if (isset($customer['id'])) {
            $form = new FormReader($customer);
            $id = $form->int('id', 'Customer', minimum: 1);
            $form->check();
            return $id;
        }
        return ['confirmed' => ($customer['confirmed'] ?? null) === true]
            + array_map(static fn (string $key): string => Validation::string($customer[$key] ?? ''),
                ['name' => 'name', 'phone' => 'phone', 'address' => 'address']);
    }

    public static function save(Db $db): Response
    {
        try {
            $data = Web::json();
            [$lines, $discount] = self::readCart($db, $data);
            $form = new FormReader($data);
            $bill = [
                'lines' => $lines, 'discount' => $discount,
                'payment_mode' => $form->choice('payment_mode', 'Payment mode', Billing::PAYMENT_MODES),
                'bill_type' => $form->choice('bill_type', 'Bill type', Billing::BILL_TYPES),
                'patient_no' => $form->text('patient_no', 'Patient ID', maxLength: 30),
                'doctor_name' => $form->text('doctor_name', 'Doctor name', maxLength: 100),
                'prescription_ref' => $form->text('prescription_ref', 'Prescription reference', maxLength: 100),
                'expected_total' => $form->money('expected_total', 'Total', allowZero: true),
                'request_token' => $form->text('request_token', 'Request', true),
            ];
            if (!preg_match('/^[0-9a-f]{32}$/D', $bill['request_token'])) {
                $form->errors[] = 'Please reload the page and try again.';
            }
            $date = $form->parsed('bill_date', 'Bill date', Validation::date(...), false);
            $form->check();
            $id = BillRequests::newBill($db, Web::actor(), Web::isManager(), $bill + ['customer' => self::readCustomer($data)],
                $date, Validation::string($data['date_reason'] ?? ''));
        } catch (SimilarCustomerWarning $warning) {
            return Response::json(['errors' => $warning->errors, 'needs_confirmation' => true], 409);
        } catch (AppError $error) {
            return Response::json(['errors' => $error->errors], 400);
        }
        Web::flash(BillRequests::pendingFor($db, $id) ? 'Bill saved with the date of today. It gets the other date when a manager '
            . 'or admin approves it. Print it after that.' : 'Bill saved.');
        return Response::json(['url' => url("/billing/$id")]);
    }

    /** Printable bill slip, followed by its payments and returns. */
    public static function detail(Db $db, int $id): Response
    {
        $bill = Billing::get($db, $id);
        $items = Billing::items($db, $id);
        $returns = Returns::forBill($db, $id);
        return Web::page($db, 'billing/detail', "Bill {$bill['bill_no']}", [
            'bill' => $bill, 'items' => $items, 'gst' => Billing::gstBreakup($items),
            'discount_rate' => Units::divideHalfUp($bill['discount'] * Units::RATE_SCALE, $bill['subtotal'] ?: 1),
            'returns' => $returns, 'returned' => Returns::summary($bill, $items, $returns), 'balance' => Payments::balance($db, $id),
            'payments' => Payments::forBill($db, $id), 'request' => BillRequests::pendingFor($db, $id),
            'message' => $bill['cancelled_at'] ? '' : BillLink::message($bill),
        ]);
    }

    /** Downloads a saved bill in PDF or Word (.docx) format only. */
    public static function download(Db $db, int $id): Response
    {
        $raw = strtolower(Request::query('format', 'pdf'));
        $format = match ($raw) {
            '', 'pdf' => 'pdf',
            'word', 'docx' => 'word',
            default => throw new ValidationError('Bill can only be downloaded as PDF or Word.'),
        };
        return self::document($db, $id, $format);
    }

    /** The PDF of a bill for a customer who got the link by WhatsApp. No login is needed. */
    public static function openLink(Db $db, string $link): Response
    {
        return self::document($db, BillLink::open($db, $link), 'pdf');
    }

    private static function document(Db $db, int $id, string $format): Response
    {
        $doc = BillDocument::load($db, $id);
        $ext = $format === 'word' ? 'docx' : 'pdf';
        $mime = $format === 'word'
            ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            : 'application/pdf';
        $file = Store::uploadFolder() . '/' . bin2hex(random_bytes(16)) . ".$ext";
        $format === 'word' ? BillDocument::writeWord($doc, $file) : BillDocument::writePdf($doc, $file);
        return Response::download($file, BillDocument::filename($doc['bill'], $format), $mime, true);
    }

    /** Records money received for a credit bill. */
    public static function receivePayment(Db $db, int $id): Response
    {
        Billing::get($db, $id);
        return Web::run(static function () use ($db, $id): void {
            $form = new FormReader();
            $amount = $form->money('amount', 'Amount');
            $mode = $form->choice('payment_mode', 'Payment mode', Payments::MODES);
            $form->check();
            Payments::receive($db, Web::actor(), $id, $amount, $mode);
        }, 'Payment saved.', "/billing/$id");
    }
}
