<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\BadValue;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\Audit;
use MedCare\Services\MedicineRequests;
use MedCare\Services\Products;
use MedCare\Services\Schedules;
use MedCare\Services\Stock;
use MedCare\Units;
use MedCare\Validation;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Medicine list, create, edit, batches and expired stock. What staff change waits for a manager or an admin. */
final class Medicines
{
    private const SENT = 'Sent to your manager. The medicine really changes only when the manager or an admin approves it.';
    private const VIEWS = ['' => 'All medicines', 'low' => 'Low stock', 'expiring' => 'Expiring in 30 days',
        'incomplete' => 'Missing details'];

    public static function index(Db $db): Response
    {
        $text = Web::searchText();
        $view = Request::query('view');
        $view = isset(self::VIEWS[$view]) ? $view : '';
        return Web::page($db, 'medicines/index', 'Medicines', [
            'page' => Page::ofQuery($db, Products::search($db, $text, $view)),
            'text' => $text, 'view' => $view, 'views' => self::VIEWS,
        ]);
    }

    /** Active medicines for the search boxes in billing and purchases. */
    public static function search(Db $db): Response
    {
        [$sql, $params] = Products::search($db, Web::searchText(), activeOnly: true);
        $result = [];
        foreach ($db->all("$sql LIMIT 20", $params) as $row) {
            $result[] = self::pickerItem($db, $row);
        }
        return Response::json($result);
    }

    /** One medicine like in the result of search(), or null when it is not sold any more. */
    public static function forPicker(Db $db, int $id): ?array
    {
        [$sql, $params] = Products::search($db, '', activeOnly: true);
        $row = $db->row("SELECT * FROM ($sql) WHERE id = ?", [...$params, $id]);
        return $row ? self::pickerItem($db, $row) : null;
    }

    private static function pickerItem(Db $db, array $row): array
    {
        $batch = Stock::nextBatch($db, $row['id']);
        $price = $batch ? $batch['rate'] : ($row['selling_price'] ?: $row['mrp']);
        return array_intersect_key($row, array_flip(['id', 'name', 'company', 'pack_size', 'stock', 'stock_loose',
            'schedule_type', 'units_per_pack']))
            + ['units_guess' => Units::guessPackUnits($row['pack_size']), 'price' => Units::rupees($price),
                'purchase_price' => Units::rupees($row['purchase_price'])];
    }

    private static function readForm(Db $db): array
    {
        $form = new FormReader();
        $data = [
            'name' => $form->text('name', 'Medicine name', true),
            'company' => $form->text('company', 'Company'),
            'pack_size' => $form->text('pack_size', 'Pack size', maxLength: 50),
            'mrp' => $form->money('mrp', 'MRP', false),
            'purchase_price' => $form->money('purchase_price', 'Purchase price', false),
            'selling_price' => $form->money('selling_price', 'Selling price', false),
            'gst_rate' => $form->rate('gst_rate', 'GST rate', false),
            'schedule_type' => null,
            'reorder_level' => $form->int('reorder_level', 'Low stock level', false),
            'hsn_code' => $form->parsed('hsn_code', 'HSN code', Validation::hsn(...), false) ?? '',
            'unit' => $form->text('unit', 'Unit', maxLength: 20) ?: 'Unit',
            'units_per_pack' => $form->int('units_per_pack', 'Tablets per strip', false, 1),
            'active' => (int) Request::has('active'),
        ];
        try {
            $data['schedule_type'] = Schedules::normalise($db, Request::form('schedule_type'));
        } catch (BadValue $error) {
            $form->errors[] = "Schedule type {$error->getMessage()}.";
        }
        $form->check();
        return $data;
    }

    public static function create(Db $db): Response
    {
        if (Request::method() === 'POST') {
            try {
                $id = Products::create($db, Web::actor(), self::readForm($db));
                Web::flash('Medicine added. Record a purchase to add stock.');
                return Web::redirect("/medicines/$id");
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'medicines/form', 'Add medicine',
            ['product' => null, 'own_prices' => 0, 'unknown_prices' => [], 'schedules' => Schedules::names($db)]);
    }

    public static function detail(Db $db, int $id): Response
    {
        $product = Products::get($db, $id);
        return Web::page($db, 'medicines/detail', $product['name'], [
            'product' => $product, 'batches' => Stock::batchesOf($db, $id),
            'requests' => MedicineRequests::pendingFor($db, $id),
            'ledger' => Page::ofQuery($db, Stock::ledger($id)),
        ]);
    }

    public static function edit(Db $db, int $id): Response
    {
        $product = Products::get($db, $id);
        if (Request::method() === 'POST') {
            try {
                $data = self::readForm($db);
                if (Web::isManager()) {
                    $changed = Products::update($db, Web::actor(), $id, $data, Request::form('admin_pin'),
                        Request::form('reason'), Request::has('update_batches'));
                } else {
                    if ($product['mrp']) {
                        // The form of staff shows a known MRP, but does not send it.
                        $data['mrp'] = $product['mrp'];
                    }
                    $changed = MedicineRequests::askForDetails($db, Web::actor(), $id, $data, Request::form('reason'),
                        Request::has('update_batches'));
                }
                Web::flash(match (true) {
                    !$changed => 'Nothing was changed.',
                    Web::isManager() => 'Changes saved.',
                    default => self::SENT,
                });
                return Web::redirect("/medicines/$id");
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        $own = Stock::countOwnPrices($db, $id);
        return Web::page($db, 'medicines/form', 'Edit medicine', ['product' => $product, 'own_prices' => $own,
            'unknown_prices' => Products::unknownPrices($product, $own), 'schedules' => Schedules::names($db),
            'requests' => MedicineRequests::pendingFor($db, $id)]);
    }

    /** Changes of medicines that staff asked for: all of the branch, or for staff their own. */
    public static function requests(Db $db): Response
    {
        $page = Page::ofQuery($db, MedicineRequests::search(Web::isManager() ? null : Web::actor()->id));
        $items = array_map(static function (array $row) use ($db): array {
            $item = MedicineRequests::decoded($row);
            return $item + ['needs_pin' => $item['status'] === 'PENDING' && MedicineRequests::needsPin($db, $item)];
        }, $page->items);
        return Web::page($db, 'medicines/requests', 'Medicine requests',
            ['page' => $page, 'items' => $items, 'waiting' => Web::waiting($db)]);
    }

    public static function decide(Db $db, int $id): Response
    {
        $isApproved = Request::form('decision') === 'approve';
        return Web::run(static fn () => $isApproved
            ? MedicineRequests::approve($db, Web::actor(), $id, Request::form('answer'), Request::form('admin_pin'))
            : MedicineRequests::reject($db, Web::actor(), $id, Request::form('answer')),
            $isApproved ? 'Approved. The medicine is changed.' : 'Rejected. The medicine was not changed.',
            '/requests/medicines');
    }

    /** What was changed on medicines, and by whom. */
    public static function changes(Db $db): Response
    {
        $text = Web::searchText();
        return Web::page($db, 'medicines/changes', 'Medicine changes',
            ['page' => Page::ofQuery($db, Audit::medicineChanges($text)), 'text' => $text]);
    }

    public static function setExpiry(Db $db, int $batchId): Response
    {
        $batch = Stock::getBatch($db, $batchId);
        return Web::run(static function () use ($db, $batchId): void {
            $form = new FormReader();
            $expiry = $form->parsed('expiry_date', 'Expiry date', Validation::expiry(...));
            $form->check();
            Web::isManager() ? Stock::setExpiry($db, Web::actor(), $batchId, $expiry)
                : MedicineRequests::askForExpiry($db, Web::actor(), $batchId, $expiry);
        }, Web::isManager() ? 'Expiry date saved.' : self::SENT, "/medicines/{$batch['product_id']}");
    }

    public static function adjust(Db $db, int $batchId): Response
    {
        $batch = Stock::getBatch($db, $batchId);
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $quantity = $form->int('quantity', 'Counted quantity');
                $loose = $form->int('loose', 'Counted loose tablets', false);
                $form->check();
                Stock::adjust($db, Web::actor(), $batchId, $quantity, Request::form('admin_pin'),
                    Request::form('reason'), $loose);
                Web::flash('Stock corrected.');
                return Web::redirect("/medicines/{$batch['product_id']}");
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'medicines/adjust', 'Correct stock', ['batch' => $batch]);
    }

    public static function batchPrices(Db $db, int $batchId): Response
    {
        $batch = Stock::getBatch($db, $batchId);
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $prices = [
                    'mrp' => $form->money('mrp', 'MRP', false),
                    'selling_price' => $form->money('selling_price', 'Selling price', false),
                    'purchase_price' => $form->money('purchase_price', 'Purchase price', false),
                ];
                $form->check();
                Stock::setPrices($db, Web::actor(), $batchId, $prices, Request::form('admin_pin'),
                    Request::form('reason'));
                Web::flash('Batch prices saved.');
                return Web::redirect("/medicines/{$batch['product_id']}");
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'medicines/batch_prices', 'Batch prices', ['batch' => $batch]);
    }

    /** Lists expired stock and writes it off. */
    public static function expired(Db $db): Response
    {
        $selected = array_map('intval', Request::formList('batch'));
        if (Request::method() === 'POST') {
            try {
                $count = Stock::writeOff($db, Web::actor(), $selected, Request::form('admin_pin'),
                    Request::form('reason'));
                Web::flash("$count batch(es) written off.");
                return Web::redirect('/expired-stock');
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'medicines/expired', 'Expired stock',
            ['batches' => Stock::expired($db), 'selected' => $selected]);
    }
}
