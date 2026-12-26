<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Branches;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Page;
use MedCare\Services\ExcelImport;
use MedCare\Services\ImportPlan;
use MedCare\Services\ImportRows;
use MedCare\Services\Settings;
use MedCare\Spreadsheet\Sheet;
use MedCare\Store;
use MedCare\Upload;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/**
 * Excel import in three steps: upload, column mapping, preview with confirmation.
 *
 * An uploaded file waits in the uploads folder as <token>.<type>, with its name,
 * mapping and price basis beside it in <token>.json.
 */
final class Import
{
    private const LIFETIME_SECONDS = 24 * 60 * 60;
    private const MAX_MEGABYTES = 16;

    private static function find(string $token): string
    {
        foreach (Sheet::FILE_TYPES as $type) {
            $file = Store::uploadFolder() . "/$token.$type";
            if (is_file($file) && is_file(self::detailsFile($token))) {
                return $file;
            }
        }
        throw new NotFoundError('This upload no longer exists. Please upload the file again.');
    }

    private static function detailsFile(string $token): string
    {
        return Store::uploadFolder() . "/$token.json";
    }

    private static function details(string $token): array
    {
        return json_decode((string) file_get_contents(self::detailsFile($token)), true, 16, JSON_THROW_ON_ERROR);
    }

    private static function saveDetails(string $token, array $details): void
    {
        file_put_contents(self::detailsFile($token),
            json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private static function remove(string $token): void
    {
        foreach (glob(Store::uploadFolder() . "/$token.*") ?: [] as $file) {
            @unlink($file);
        }
    }

    private static function removeOld(): void
    {
        foreach (glob(Store::uploadFolder() . '/*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - self::LIFETIME_SECONDS) {
                @unlink($file);
            }
        }
    }

    public static function upload(Db $db): Response
    {
        if (Request::method() === 'POST') {
            $opened = Branches::current();
            $token = bin2hex(random_bytes(16));
            try {
                $branch = Request::form('branch');
                if (!Branches::exists($branch)) {
                    throw new ValidationError('Please choose the branch that this medicine stock belongs to.');
                }
                // Only admins get here, and they can work in every branch. The file waits in the folder of the
                // chosen branch, and the next steps open there.
                Branches::setCurrent($branch);
                self::removeOld();
                $upload = Upload::receive('file', self::MAX_MEGABYTES);
                if (!in_array($upload->type(), Sheet::FILE_TYPES, true)) {
                    throw new ValidationError('Only .xlsx, .xls and .csv files can be imported.');
                }
                $file = Store::uploadFolder() . "/$token.{$upload->type()}";
                $upload->moveTo($file);
                ImportRows::readFile($file); // refuses unreadable files at once
                self::saveDetails($token, ['file_name' => $upload->name]);
                return Web::redirect("/import/$token/mapping");
            } catch (AppError $error) {
                self::remove($token);
                Branches::setCurrent($opened);
                Web::flashErrors($error);
            }
        }
        return Web::page($db, 'excel/upload', 'Excel import', ['max_megabytes' => self::MAX_MEGABYTES]);
    }

    public static function mapping(Db $db, string $token): Response
    {
        $sheet = ImportRows::readFile(self::find($token));
        $details = self::details($token);
        if (Request::method() === 'POST') {
            $mapping = [];
            foreach (array_keys(ImportRows::FIELDS) as $key) {
                if (preg_match('/^[0-9]{1,5}$/D', Request::form($key))) {
                    $mapping[$key] = (int) Request::form($key);
                }
            }
            $basis = ['sale' => Request::has('sale_without_gst'), 'purchase' => Request::has('purchase_without_gst')];
            try {
                ImportRows::checkMapping($mapping, $sheet->headers);
                ImportRows::saveMapping($db, $mapping, $sheet->headers);
                self::saveDetails($token,
                    ['file_name' => $details['file_name'], 'mapping' => $mapping, 'basis' => $basis]);
                return Web::redirect("/import/$token/preview");
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        } else {
            $mapping = $details['mapping']
                ?? ImportRows::suggestMapping($sheet->headers, Settings::get($db, 'excel_mapping'));
            $basis = $details['basis'] ?? ImportRows::suggestBasis($db, $sheet, $mapping);
        }
        $firstRow = array_slice($sheet->rows, 0, 1)[0];
        return Web::page($db, 'excel/mapping', 'Map columns', [
            'sheet' => $sheet, 'mapping' => $mapping, 'basis' => $basis, 'file_name' => $details['file_name'],
            'first_row' => array_values(array_map(Validation::string(...), $firstRow)),
        ]);
    }

    public static function preview(Db $db, string $token): Response
    {
        $file = self::find($token);
        $details = self::details($token);
        if (!isset($details['mapping'])) {
            return Web::redirect("/import/$token/mapping");
        }
        $sheet = ImportRows::readFile($file);
        if (Request::method() === 'POST') {
            try {
                $plan = ExcelImport::apply($db, Web::actor(), $sheet, $details['mapping'], $details['basis'],
                    Request::form('digest'), $details['file_name'], Request::form('admin_pin'),
                    Request::form('reason'));
                self::remove($token);
                Web::flash('Import into ' . Branches::label() . " finished: {$plan->count('Create')} new medicines, "
                    . "{$plan->count('Update')} rows with updates, {$plan->count('No change')} unchanged, "
                    . count($plan->errors) . ' rows skipped.');
                return Web::redirect('/medicines');
            } catch (AppError $error) {
                Web::flashErrors($error);
            }
        }
        $plan = ImportPlan::build($db, $sheet, $details['mapping'], $details['basis']);
        $show = Request::query('show');
        return Web::page($db, 'excel/preview', 'Import preview', [
            'token' => $token, 'plan' => $plan, 'show' => $show, 'basis' => $details['basis'],
            'file_name' => $details['file_name'],
            'page' => Page::ofList(match ($show) {
                'errors' => $plan->errors, 'check' => $plan->toCheck(), default => $plan->rows,
            }),
        ]);
    }

    public static function cancel(Db $db, string $token): Response
    {
        self::find($token);
        self::remove($token);
        Web::flash('Import cancelled. Nothing was changed.', 'info');
        return Web::redirect('/import');
    }
}
