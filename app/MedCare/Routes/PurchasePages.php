<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\Purchases;
use MedCare\Services\Stock;
use MedCare\Validation;
use MedCare\Web;
use Portal\Response;

/** Record and view purchases. */
final class PurchasePages
{
    public static function index(Db $db): Response
    {
        $text = Web::searchText();
        return Web::page($db, 'purchases/index', 'Purchases',
            ['page' => Page::ofQuery($db, Purchases::search($text)), 'text' => $text]);
    }

    public static function create(Db $db): Response
    {
        return Web::page($db, 'purchases/new', 'Record purchase');
    }

    public static function save(Db $db): Response
    {
        try {
            $data = Web::json();
            $form = new FormReader($data);
            $supplier = $form->text('supplier', 'Supplier', true);
            $invoiceNo = $form->text('invoice_no', 'Invoice number', true, 50);
            $date = $form->parsed('purchase_date', 'Purchase date', Validation::date(...));
            $lines = [];
            foreach (Web::jsonLines($data) as $index => $item) {
                $line = new FormReader($item);
                $lines[] = [
                    'product_id' => $line->int('product_id', 'Medicine', minimum: 1),
                    'batch_no' => $line->text('batch_no', 'Batch number', true, Stock::MAX_BATCH_NO_LENGTH),
                    'expiry_date' => $line->parsed('expiry_date', 'Expiry date', Validation::expiry(...)),
                    'quantity' => $line->int('quantity', 'Quantity', minimum: 1),
                    'purchase_price' => $line->money('purchase_price', 'Purchase price'),
                ];
                foreach ($line->errors as $message) {
                    $form->errors[] = 'Line ' . ($index + 1) . ": $message";
                }
            }
            $form->check();
            $id = Purchases::record($db, Web::actor(), $supplier, $invoiceNo, $date, $lines,
                ($data['update_prices'] ?? null) === true, Validation::string($data['admin_pin'] ?? ''),
                Validation::string($data['reason'] ?? ''));
        } catch (AppError $error) {
            return Response::json(['errors' => $error->errors], 400);
        }
        Web::flash('Purchase saved and stock added.');
        return Response::json(['url' => url("/purchases/$id")]);
    }

    public static function detail(Db $db, int $id): Response
    {
        $purchase = Purchases::get($db, $id);
        return Web::page($db, 'purchases/detail', "Purchase {$purchase['invoice_no']}",
            ['purchase' => $purchase, 'items' => Purchases::items($db, $id)]);
    }
}
