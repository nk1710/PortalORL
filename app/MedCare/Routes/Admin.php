<?php
declare(strict_types=1);

namespace MedCare\Routes;

use MedCare\AppError;
use MedCare\Db;
use MedCare\FormReader;
use MedCare\Page;
use MedCare\Services\Audit;
use MedCare\Services\Backup;
use MedCare\Services\Pin;
use MedCare\Services\Schedules;
use MedCare\Services\Settings;
use MedCare\Services\Users;
use MedCare\Store;
use MedCare\Upload;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web;
use Portal\Request;
use Portal\Response;

/** Admin settings, backups, users and the audit log viewer. */
final class Admin
{
    private const MAX_BACKUP_MEGABYTES = 64;

    public static function index(Db $db): Response
    {
        return Web::page($db, 'admin/index', 'Admin settings',
            ['schedule_rules' => Schedules::all($db), 'backups' => Backup::all()]);
    }

    public static function saveStore(Db $db): Response
    {
        return Web::run(static function () use ($db): void {
            $form = new FormReader();
            $new = [
                'store_name' => $form->text('store_name', 'Store name', true),
                'store_address' => $form->text('store_address', 'Address', maxLength: 300),
                'store_phone' => $form->parsed('store_phone', 'Phone', Validation::phone(...), false) ?? '',
                'gst_number' => strtoupper($form->text('gst_number', 'GST number', maxLength: 15)),
                'default_gst_rate' => $form->rate('default_gst_rate', 'Default GST rate'),
                'low_stock_level' => $form->int('low_stock_level', 'Low stock level'),
                'bill_discount_rate' => $form->rate('bill_discount_rate', 'Discount on bills'),
                'discount_editable' => Request::has('discount_editable'),
            ];
            if ($new['gst_number'] !== '' && !preg_match('/^[A-Z0-9]{15}$/D', $new['gst_number'])) {
                $form->errors[] = 'GST number must have 15 letters and digits.';
            }
            $form->check();
            $db->transaction(static function () use ($db, $new): void {
                $current = Settings::all($db);
                $changed = array_filter($new, static fn (mixed $value, string $key): bool
                    => $value !== $current[$key], ARRAY_FILTER_USE_BOTH);
                foreach ($changed as $key => $value) {
                    Settings::save($db, $key, $value);
                }
                if ($changed) {
                    Audit::record($db, Web::actor(), 'UPDATE', 'settings',
                        old: array_intersect_key($current, $changed), new: $changed);
                }
            });
        }, 'Store details saved.', '/admin');
    }

    public static function changePin(Db $db): Response
    {
        return Web::run(static function () use ($db): void {
            if (Request::form('new_pin') !== Request::form('new_pin_repeat')) {
                throw new ValidationError('The two new PINs are not the same.');
            }
            Pin::change($db, Web::actor(), Request::form('current_pin'), Request::form('new_pin'));
        }, 'Admin PIN changed.', '/admin');
    }

    /** Saves the tick boxes of all schedule types at once. */
    public static function saveSchedules(Db $db): Response
    {
        return Web::run(static function () use ($db): void {
            $db->transaction(static function () use ($db): void {
                $ticked = Request::formList('required');
                foreach (Schedules::all($db) as $rule) {
                    $required = in_array($rule['schedule_type'], $ticked, true);
                    if ($required !== (bool) $rule['requires_prescription']) {
                        Schedules::setRule($db, Web::actor(), $rule['schedule_type'], $required);
                    }
                }
            });
        }, 'Scheduled-drug rules saved.', '/admin');
    }

    public static function addSchedule(Db $db): Response
    {
        return Web::run(static fn () => Schedules::add($db, Web::actor(), Request::form('name'),
            Request::has('requires_prescription')), 'Schedule type added.', '/admin');
    }

    // --- Backups -----------------------------------------------------------------

    public static function createBackup(Db $db): Response
    {
        Web::flash('Backup ' . Backup::createManual($db, Web::actor())
            . ' saved. Download it too, so that you have a copy outside the website.');
        return Web::redirect('/admin');
    }

    public static function downloadBackup(Db $db, string $name): Response
    {
        $file = Backup::find($name);
        Audit::record($db, Web::actor(), 'BACKUP_DOWNLOAD', 'database', $name);
        return Response::download($file, $name, 'application/vnd.sqlite3');
    }

    public static function uploadBackup(Db $db): Response
    {
        return Web::run(static fn () => Backup::upload($db, Web::actor(),
            Upload::receive('file', self::MAX_BACKUP_MEGABYTES)),
            'Backup uploaded. Choose it below to restore it.', '/admin');
    }

    /** Gets the store instead of the database, because the database file is replaced. */
    public static function restoreBackup(Store $store): Response
    {
        try {
            Backup::restore($store, Web::actor(), Request::form('backup'), Request::form('admin_pin'),
                Request::form('reason'));
        } catch (AppError $error) {
            Web::flashErrors($error);
            return Web::redirect('/admin');
        }
        Web::logOut(); // the restored data can contain other users and passwords
        Web::flash('Backup restored. Please log in again.');
        return Web::redirect('/login');
    }

    /** Gets the store like restoreBackup(). */
    public static function startEmpty(Store $store): Response
    {
        try {
            Backup::startEmpty($store, Web::actor(), Request::form('branch_name'), Request::form('empty_pin'));
            Web::flash('The pharmacy is empty now. The old data is in the list of backups as "Before empty". Please download it.');
        } catch (AppError $error) {
            Web::flashErrors($error);
        }
        return Web::redirect('/admin');
    }

    // --- Users and audit log -------------------------------------------------------

    public static function users(Db $db): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static fn () => Users::create($db, Web::actor(), Request::form('username'),
                Request::form('password'), Request::form('role')), 'User added.', '/admin/users');
        }
        return Web::page($db, 'admin/users', 'Users', ['users' => Users::all($db)]);
    }

    public static function editUser(Db $db, int $id): Response
    {
        return Web::run(static function () use ($db, $id): void {
            Users::update($db, Web::actor(), $id, Request::form('role'), Request::has('active'),
                Request::form('new_password'));
            if ($id === Web::actor()->id) {
                Web::refreshCredential($db);
            }
        }, 'User saved.', '/admin/users');
    }

    public static function auditLog(Db $db): Response
    {
        $text = Web::searchText();
        $page = Page::ofQuery($db, Audit::search($text));
        foreach ($page->items as $index => $entry) {
            $page->items[$index]['old'] = json_decode($entry['old_value'] ?? '{}', true);
            $page->items[$index]['new'] = json_decode($entry['new_value'] ?? '{}', true);
        }
        return Web::page($db, 'admin/audit', 'Audit log', ['page' => $page, 'text' => $text]);
    }
}
