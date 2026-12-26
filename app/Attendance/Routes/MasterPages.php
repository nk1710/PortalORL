<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Branches;
use Attendance\Month;
use Attendance\Services\Documents;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Leaves;
use Attendance\Services\MasterData;
use Attendance\Services\Shifts;
use Attendance\Web;
use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Upload;
use MedCare\Web as Shared;
use Portal\Request;
use Portal\Response;

/** Pages of an admin for the master data, and for the profile and the documents of each employee. */
final class MasterPages
{
    private const STATUSES = ['active', 'left', 'all'];

    /** @return array{string, string, int, string} text, branch, department and status */
    private static function filters(): array
    {
        $branch = Request::query('branch');
        $status = Request::query('status', 'active');
        return [Shared::searchText(), Branches::exists($branch) ? $branch : '', (int) Request::query('department'),
            in_array($status, self::STATUSES, true) ? $status : 'active'];
    }

    public static function index(Db $db): Response
    {
        [$text, $branch, $department, $status] = $filters = self::filters();
        return Web::page('admin/master', 'Master data', ['text' => $text, 'branch' => $branch, 'department' => $department,
            'status' => $status, 'departments' => Shifts::departments($db),
            'page' => Page::ofQuery($db, Employees::search(...$filters))]);
    }

    public static function export(Db $db): Response
    {
        return AttendancePages::excel(Files::masterData($db->all(...Employees::search(...self::filters()))), 'master-data');
    }

    public static function import(Db $db): Response
    {
        $result = null;
        if (Request::method() === 'POST') {
            try {
                $form = new FormReader();
                $month = $form->parsed('month', 'Changed salaries count from', Month::parse(...));
                $form->check();
                $result = AttendancePages::withUpload(static fn (string $file): array => MasterData::import($db, Web::actor(),
                    $file, $month, Request::has('add_departments'), Request::has('take_codes')));
            } catch (AppError $error) {
                Shared::flashErrors($error);
            }
        }
        return Web::page('admin/master_import', 'Import master data', ['result' => $result]);
    }

    public static function profile(Db $db, int $id): Response
    {
        $employee = Employees::get($db, $id);
        return Web::page('admin/profile', $employee['name'], ['employee' => $employee,
            'documents' => Documents::of($db, $id), 'salary' => Employees::salary($db, $id, Month::current()),
            'leave' => Leaves::balance($db, $employee)]);
    }

    public static function addDocuments(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): string {
            $form = new FormReader();
            $note = $form->text('note', 'Note', false, 100);
            $form->check();
            $uploads = Upload::receiveAll('files', Documents::MAX_MB);
            Documents::add($db, Web::actor(), $id, Request::form('kind'), $note, $uploads);
            return count($uploads) === 1 ? 'The document was uploaded.' : count($uploads) . ' documents were uploaded.';
        }, '', "/admin/master/$id");
    }

    public static function document(Db $db, int $id): Response
    {
        $document = Documents::get($db, $id);
        [$file, $type] = Documents::file($document);
        return Request::query('download') === '' ? Response::inline($file, $type)
            : Response::download($file, "{$document['code']}-" . strtolower($document['kind']) . ".{$document['type']}", $type);
    }

    public static function deleteDocument(Db $db, int $id): Response
    {
        $employee = Documents::get($db, $id)['employee_id'];
        return Web::run(static fn () => Documents::delete($db, Web::actor(), $id), 'The document was deleted.',
            "/admin/master/$employee");
    }
}
