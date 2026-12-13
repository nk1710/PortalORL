<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Db;
use MedCare\Page;
use MedCare\Services\Billing;
use MedCare\Services\Customers;
use MedCare\SimilarCustomerWarning;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Customer list and bill history. */
final class CustomerPages
{
    public static function index(Db $db): Response
    {
        $text = Web::searchText();
        return Web::page($db, 'customers/index', 'Customers',
            ['page' => Page::ofQuery($db, Customers::search($text)), 'text' => $text]);
    }

    /** Customers for the search box in billing. */
    public static function search(Db $db): Response
    {
        [$sql, $params] = Customers::search(Web::searchText());
        return Response::json(array_map(static fn (array $row): array
            => ['id' => $row['id'], 'name' => $row['name'], 'phone' => $row['phone'] ?? ''],
            $db->all("$sql LIMIT 20", $params)));
    }

    public static function create(Db $db): Response
    {
        $similar = false;
        if (Request::method() === 'POST') {
            try {
                $id = Customers::create($db, Request::form('name'), Request::form('phone'),
                    Request::form('address'), Request::has('confirmed'));
                Web::flash('Customer added.');
                return Web::redirect("/customers/$id");
            } catch (SimilarCustomerWarning $warning) {
                $similar = true;
                Web::flash($warning->getMessage(), 'warning');
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'customers/form', 'Add customer', ['similar' => $similar]);
    }

    public static function detail(Db $db, int $id): Response
    {
        $customer = Customers::get($db, $id);
        return Web::page($db, 'customers/detail', $customer['name'],
            ['customer' => $customer, 'page' => Page::ofQuery($db, Billing::search(customerId: $id))]);
    }
}
