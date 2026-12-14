<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\Db;
use MedCare\Services\Alerts;
use MedCare\Services\BillRequests;
use MedCare\Web;
use Portal\Response;

/** News for the popup, which open pages ask for every half minute. */
final class AlertPages
{
    public static function index(Db $db): Response
    {
        return Response::json(Alerts::load($db, Web::user())
            + ['pending' => Web::isManager() ? BillRequests::countPending($db) : 0]);
    }

    public static function seen(Db $db): Response
    {
        $seen = Web::json()['seen'] ?? null;
        Alerts::markSeen($db, Web::user(), is_array($seen) ? $seen : []);
        return Response::json(['ok' => true]);
    }
}
