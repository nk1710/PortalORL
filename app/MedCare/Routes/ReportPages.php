<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\BadValue;
use MedCare\Clock;
use MedCare\Db;
use MedCare\HttpError;
use MedCare\Page;
use MedCare\Services\Dashboard;
use MedCare\Services\Reports;
use MedCare\Store;
use MedCare\Validation;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Start page, report screens and their Excel and CSV files. */
final class ReportPages
{
    private const MAX_PERIOD_DAYS = 3660;
    private const FILE_TYPES = [
        'excel' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'csv' => ['csv', 'text/csv; charset=utf-8'],
    ];

    public static function dashboard(Db $db): Response
    {
        return Web::page($db, 'dashboard', 'Dashboard', ['figures' => Dashboard::load($db)]);
    }

    public static function index(Db $db): Response
    {
        return Web::redirect('/reports/sales-by-day');
    }

    private static function find(string $name): array
    {
        return Reports::all()[$name] ?? throw HttpError::notFound();
    }

    /** Reads the date range. Falls back to a sensible one when it is not valid. */
    private static function period(string $name): array
    {
        $today = Clock::today();
        [$year, $month] = array_map('intval', explode('-', $today));
        $default = $name === 'sales-by-month'
            ? sprintf('%d-04-01', $month >= 4 ? $year : $year - 1) : substr($today, 0, 8) . '01';
        try {
            $start = Validation::date(Request::query('start') ?: $default);
            $end = Validation::date(Request::query('end') ?: $today);
        } catch (BadValue) {
            Web::flash('The dates are not valid. The default period is shown.', 'danger');
            return [$default, $today];
        }
        if ($start > $end || Clock::daysBetween($start, $end) > self::MAX_PERIOD_DAYS) {
            Web::flash('The start date must be before the end date, and at most 10 years earlier.', 'danger');
            return [$default, $today];
        }
        return [$start, $end];
    }

    /** Net sales and profit per period in rupees, including periods without any sales. */
    private static function chart(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $byPeriod = array_column($rows, null, 'period');
        $length = strlen($rows[0]['period']); // 10 for a day, 7 for a month
        $last = end($rows)['period'];
        $day = $length === 10 ? $rows[0]['period'] : $rows[0]['period'] . '-01';
        $chart = ['labels' => [], 'net_sales' => [], 'profit' => []];
        while (($period = substr($day, 0, $length)) <= $last) {
            $chart['labels'][] = $period;
            foreach (['net_sales', 'profit'] as $key) {
                $chart[$key][] = ($byPeriod[$period][$key] ?? 0) / 100;
            }
            $day = $length === 10 ? Clock::addDays($day, 1)
                : (new \DateTimeImmutable($day))->modify('+1 month')->format('Y-m-d');
        }
        return $chart;
    }

    public static function show(Db $db, string $name): Response
    {
        $report = self::find($name);
        [$start, $end] = self::period($name);
        $rows = $report['load']($db, $start, $end);
        return Web::page($db, 'reports/show', $report['title'], [
            'report' => $report, 'name' => $name, 'reports' => Reports::all(), 'start' => $start, 'end' => $end,
            'page' => Page::ofList($rows), 'totals' => $rows ? Reports::totals($report, $rows) : [],
            'chart' => $report['chart'] ? self::chart($rows) : [],
            'without_cost' => Reports::hasColumn($report, 'profit')
                ? Reports::summary($db, $start, $end)['without_cost'] : 0,
            'write_off_cost' => $name === 'profit' ? Reports::writeOffCost($db, $start, $end) : 0,
        ]);
    }

    /** Downloads the whole report. */
    public static function export(Db $db, string $name): Response
    {
        $report = self::find($name);
        $format = Request::query('format') === 'csv' ? 'csv' : 'excel';
        [$extension, $type] = self::FILE_TYPES[$format];
        [$start, $end] = self::period($name);
        $rows = $report['load']($db, $start, $end);
        $file = Store::uploadFolder() . '/' . bin2hex(random_bytes(16)) . ".$extension";
        $format === 'csv' ? Reports::writeCsv($report, $rows, $file) : Reports::writeExcel($report, $rows, $file);
        $period = $report['uses_dates'] ? "{$start}_to_$end" : Clock::today();
        return Response::download($file, "$name-$period.$extension", $type, true);
    }
}
