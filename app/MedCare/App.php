<?php
declare(strict_types=1);

namespace MedCare;

use MedCare\Routes\Accounts;
use MedCare\Routes\Admin;
use MedCare\Routes\AlertPages;
use MedCare\Routes\BillChanges;
use MedCare\Routes\Bills;
use MedCare\Routes\CashPages;
use MedCare\Routes\CustomerPages;
use MedCare\Routes\Import;
use MedCare\Routes\Medicines;
use MedCare\Routes\PurchasePages;
use MedCare\Routes\ReportPages;
use MedCare\Services\Backup;
use MedCare\Services\Users;
use Portal\Log;
use Portal\Request;
use Portal\Response;

/** MedCare: medicines, bills, purchases and reports of the hospital pharmacy. */
final class App
{
    public const NAME = 'MedCare';
    public const VERSION = '2.1.0';

    private const PUBLIC = 'public';
    private const USER = 'user';
    private const MANAGER = 'manager';
    private const ADMIN = 'admin';

    /** [methods, address, who may use it, function]. Functions get the database and the {parts}. */
    private const ROUTES = [
        ['GET POST', '/setup', self::PUBLIC, [Accounts::class, 'setup']],
        ['GET POST', '/login', self::PUBLIC, [Accounts::class, 'logIn']],
        ['POST', '/logout', self::PUBLIC, [Accounts::class, 'logOut']],
        ['GET', '/', self::USER, [ReportPages::class, 'dashboard']],

        ['GET', '/billing', self::USER, [Bills::class, 'index']],
        ['GET', '/billing/new', self::USER, [Bills::class, 'create']],
        ['POST', '/billing/new', self::USER, [Bills::class, 'save']],
        ['POST', '/billing/quote', self::USER, [Bills::class, 'quote']],
        ['GET', '/billing/{id}', self::USER, [Bills::class, 'detail']],
        ['GET', '/billing/{id}/download', self::USER, [Bills::class, 'download']],
        ['POST', '/billing/{id}/payment', self::USER, [Bills::class, 'receivePayment']],
        ['GET POST', '/billing/{id}/return', self::USER, [BillChanges::class, 'returnItems']],
        ['GET', '/billing/{id}/correct', self::USER, [BillChanges::class, 'correct']],
        ['POST', '/billing/{id}/correct', self::USER, [BillChanges::class, 'saveDetails']],
        ['POST', '/billing/{id}/cancel', self::USER, [BillChanges::class, 'cancel']],
        ['GET', '/requests', self::USER, [BillChanges::class, 'requests']],
        ['POST', '/requests/{id}', self::MANAGER, [BillChanges::class, 'decide']],
        ['GET', '/requests/medicines', self::USER, [Medicines::class, 'requests']],
        ['POST', '/requests/medicines/{id}', self::MANAGER, [Medicines::class, 'decide']],
        ['GET', '/b/{link}', self::PUBLIC, [Bills::class, 'openLink']],

        ['GET', '/alerts', self::USER, [AlertPages::class, 'index']],
        ['POST', '/alerts/seen', self::USER, [AlertPages::class, 'seen']],

        ['GET POST', '/expenses', self::USER, [CashPages::class, 'expenses']],
        ['POST', '/expenses/{id}/cancel', self::MANAGER, [CashPages::class, 'cancelExpense']],
        ['GET', '/expenses/{id}/proof', self::USER, [CashPages::class, 'expenseProof']],
        ['GET POST', '/bank-deposits', self::USER, [CashPages::class, 'deposits']],
        ['POST', '/bank-deposits/{id}/cancel', self::MANAGER, [CashPages::class, 'cancelDeposit']],
        ['GET', '/bank-deposits/{id}/proof', self::USER, [CashPages::class, 'depositProof']],

        ['GET', '/medicines', self::USER, [Medicines::class, 'index']],
        ['GET', '/medicines/search', self::USER, [Medicines::class, 'search']],
        ['GET POST', '/medicines/new', self::USER, [Medicines::class, 'create']],
        ['GET', '/medicines/changes', self::MANAGER, [Medicines::class, 'changes']],
        ['GET', '/medicines/{id}', self::USER, [Medicines::class, 'detail']],
        ['GET POST', '/medicines/{id}/edit', self::USER, [Medicines::class, 'edit']],
        ['POST', '/medicines/batches/{id}/expiry', self::USER, [Medicines::class, 'setExpiry']],
        ['GET POST', '/medicines/batches/{id}/adjust', self::ADMIN, [Medicines::class, 'adjust']],
        ['GET POST', '/medicines/batches/{id}/prices', self::ADMIN, [Medicines::class, 'batchPrices']],
        ['GET POST', '/expired-stock', self::ADMIN, [Medicines::class, 'expired']],

        ['GET', '/customers', self::USER, [CustomerPages::class, 'index']],
        ['GET', '/customers/search', self::USER, [CustomerPages::class, 'search']],
        ['GET POST', '/customers/new', self::USER, [CustomerPages::class, 'create']],
        ['GET', '/customers/{id}', self::USER, [CustomerPages::class, 'detail']],

        ['GET', '/purchases', self::USER, [PurchasePages::class, 'index']],
        ['GET', '/purchases/new', self::USER, [PurchasePages::class, 'create']],
        ['POST', '/purchases/new', self::USER, [PurchasePages::class, 'save']],
        ['GET', '/purchases/{id}', self::USER, [PurchasePages::class, 'detail']],

        ['GET POST', '/import', self::ADMIN, [Import::class, 'upload']],
        ['GET POST', '/import/{token}/mapping', self::ADMIN, [Import::class, 'mapping']],
        ['GET POST', '/import/{token}/preview', self::ADMIN, [Import::class, 'preview']],
        ['POST', '/import/{token}/cancel', self::ADMIN, [Import::class, 'cancel']],

        ['GET', '/reports', self::USER, [ReportPages::class, 'index']],
        ['GET', '/reports/{name}', self::USER, [ReportPages::class, 'show']],
        ['GET', '/reports/{name}/export', self::USER, [ReportPages::class, 'export']],

        ['GET', '/admin', self::ADMIN, [Admin::class, 'index']],
        ['POST', '/admin/store', self::ADMIN, [Admin::class, 'saveStore']],
        ['POST', '/admin/pin', self::ADMIN, [Admin::class, 'changePin']],
        ['POST', '/admin/schedules', self::ADMIN, [Admin::class, 'saveSchedules']],
        ['POST', '/admin/schedules/new', self::ADMIN, [Admin::class, 'addSchedule']],
        ['POST', '/admin/backup', self::ADMIN, [Admin::class, 'createBackup']],
        ['POST', '/admin/backup/upload', self::ADMIN, [Admin::class, 'uploadBackup']],
        ['POST', '/admin/backup/restore', self::ADMIN, [Admin::class, 'restoreBackup']],
        ['POST', '/admin/empty', self::ADMIN, [Admin::class, 'startEmpty']],
        ['GET', '/admin/backup/{file}', self::ADMIN, [Admin::class, 'downloadBackup']],
        ['GET POST', '/admin/users', self::ADMIN, [Admin::class, 'users']],
        ['POST', '/admin/users/{id}', self::ADMIN, [Admin::class, 'editUser']],
        ['GET', '/admin/audit', self::ADMIN, [Admin::class, 'auditLog']],
    ];
    private const PARTS = ['{id}' => '([0-9]{1,15})', '{token}' => '([0-9a-f]{32})', '{name}' => '([a-z-]{1,40})',
        '{file}' => '([a-z0-9.-]{1,80})', '{link}' => '([0-9]{1,15}-[0-9]{10,11}-[0-9a-f]{32})'];

    private static string $currentPath = '/';

    public static function currentPath(): string
    {
        return self::$currentPath;
    }

    public static function handle(string $path): Response
    {
        if ($path === '/') {
            return new Response(view('medcare/branches'));
        }
        if (!preg_match('#^/([a-z]+)(/.*)?$#D', $path, $match) || !Branches::exists($match[1])) {
            return new Response(view('message', [
                'title' => 'Not found',
                'message' => 'This page does not exist.',
            ]), 404);
        }
        $branch = $match[1];
        self::$currentPath = $match[2] ?? '/';
        Branches::setCurrent($branch);

        // Always the session first and then the lock of the store. Otherwise a request that replaces the database
        // and another one of the same browser would wait for each other forever.
        Web::startSession(self::$currentPath === '/alerts');
        $store = new Store($branch);
        // The database is always taken from the store, because a restore replaces it.
        Web::loadUser($store->db(), $branch);
        try {
            return self::dispatch($store, self::$currentPath);
        } catch (HttpError $error) {
            return self::problem($store->db(), $error->status, $error->title, [$error->getMessage()]);
        } catch (NotFoundError $error) {
            return self::problem($store->db(), 404, 'Not found', $error->errors);
        } catch (AppError $error) {
            return self::problem($store->db(), 400, 'Not possible', $error->errors);
        }
    }

    private static function dispatch(Store $store, string $path): Response
    {
        if (Request::isTooLarge()) {
            throw new HttpError(413, 'File too large', 'The file is too large for the server.');
        }
        [$access, $function, $parts] = self::find($path);
        if (Request::method() !== 'GET' && !Web::hasValidCsrfToken()) {
            if (Web::user() !== null) {
                throw new HttpError(400, 'Page expired',
                    'This page has expired. Please go back, reload it and try again.');
            }
            if (Request::wantsJson()) {
                return self::sessionEnded();
            }
            Web::flash('This page was open for too long. Please try again.', 'warning');
            return Web::redirect('/login');
        }
        $isSetup = $function === [Accounts::class, 'setup'];
        if (!Users::isSetupDone($store->db())) {
            return $isSetup ? $function($store->db()) : Web::redirect('/setup');
        }
        if ($access !== self::PUBLIC && Web::user() === null) {
            return Request::wantsJson() ? self::sessionEnded() : Web::redirect('/login');
        }
        if (($access === self::ADMIN && !Web::isAdmin()) || ($access === self::MANAGER && !Web::isManager())) {
            throw HttpError::notAllowed();
        }
        if (Web::user()) {
            self::backUpToday($store->db());
        }
        // These actions replace the database file, so they get the whole store.
        $replaces = in_array($function, [[Admin::class, 'restoreBackup'], [Admin::class, 'startEmpty']], true);
        return $function($replaces ? $store : $store->db(), ...$parts);
    }

    private static function sessionEnded(): Response
    {
        return Response::json(['errors' => ['Your session has ended. Please log in again.']], 401);
    }

    /** @return array{string, array{class-string, string}, list<int|string>} */
    private static function find(string $path): array
    {
        $pathExists = false;
        foreach (self::ROUTES as [$methods, $address, $access, $function]) {
            $pattern = '#^' . strtr(preg_quote($address, '#'), array_combine(
                array_map(static fn (string $part): string => preg_quote($part, '#'), array_keys(self::PARTS)),
                self::PARTS)) . '$#D';
            if (!preg_match($pattern, $path, $match)) {
                continue;
            }
            $pathExists = true;
            if (in_array(Request::method(), explode(' ', $methods), true)) {
                $isId = str_contains($address, '{id}');
                return [$access, $function, array_map(
                    static fn (string $part): int|string => $isId ? (int) $part : $part, array_slice($match, 1))];
            }
        }
        throw $pathExists
            ? new HttpError(405, 'Not possible', 'This action is not possible from here.') : HttpError::notFound();
    }

    /** The first visit of a day makes the daily backup. A failure must not stop the work. */
    private static function backUpToday(Db $db): void
    {
        try {
            Backup::runDaily($db);
        } catch (\Throwable $error) {
            Log::error($error);
            if (Web::isAdmin() && Request::method() === 'GET' && !Request::wantsJson()) {
                Web::flash('The daily backup could not be made. Please check the free space of the hosting.',
                    'warning');
            }
        }
    }

    private static function problem(Db $db, int $status, string $title, array $messages): Response
    {
        if (Request::wantsJson()) {
            return Response::json(['errors' => $messages], $status);
        }
        return Web::page($db, 'error', $title, ['title' => $title, 'messages' => $messages], $status);
    }
}
