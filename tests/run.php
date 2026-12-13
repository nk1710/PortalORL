<?php
/** Checks the most important rules with a temporary database: php tests/run.php */
declare(strict_types=1);

use MedCare\Actor;
use MedCare\AppError;
use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\PinError;
use MedCare\Routes\Bills;
use MedCare\Services\Backup;
use MedCare\Services\BillDocument;
use MedCare\Services\Billing;
use MedCare\Services\Payments;
use MedCare\Services\Pin;
use MedCare\Services\Products;
use MedCare\Services\Purchases;
use MedCare\Services\Returns;
use MedCare\Services\Stock;
use MedCare\Services\Users;
use MedCare\Store;
use MedCare\Units;
use MedCare\Validation;
use MedCare\ValidationError;
use MedCare\Web;

if (PHP_SAPI !== 'cli') {
    exit;
}
$folder = sys_get_temp_dir() . '/portal-test-' . bin2hex(random_bytes(6));
putenv("PORTAL_DATA_DIR=$folder");
require __DIR__ . '/../app/bootstrap.php';
ini_set('display_errors', '1');

$failed = $count = 0;
$check = static function (string $name, mixed $expected, mixed $actual) use (&$failed, &$count): void {
    $count++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAILED: $name\n  expected " . var_export($expected, true) . "\n  got " . var_export($actual, true) . "\n";
    }
};
/** The class of the error that an action ends with. */
$error = static function (callable $action): string {
    try {
        $action();
        return 'none';
    } catch (AppError $error) {
        return $error::class;
    }
};

// Money, GST and dates
$check('GST is part of the price', [10000, 1200], Units::splitGst(11200, 1200));
$check('discount shares add up', 100, array_sum(Units::allocate(100, [1, 1, 1])));
$check('halves are rounded up', 10100, Units::roundToRupee(10050));
$check('Indian grouping', '₹12,34,567.80', Units::formatMoney(123456780));
$check('money is exact', 1999, Validation::money('19.99'));
$check('expiry without a day is the end of the month', '2028-02-29', Validation::expiry('02/2028'));
$check('financial year', ['2025-26', '2026-27'],
    [Billing::financialYear('2026-03-31'), Billing::financialYear('2026-04-01')]);

// Setup, stock and a bill
$store = new Store();
$db = $store->db();
Users::firstRunSetup($db, 'Test', 'owner', 'correct-horse', '4821');
$actor = new Actor(1, 'owner');
$check('login', [1, null], [Users::authenticate($db, 'owner', 'correct-horse')['id'] ?? null,
    Users::authenticate($db, 'owner', 'wrong-horse')]);
$id = Products::create($db, $actor, ['name' => 'Paracetamol', 'mrp' => 11200, 'purchase_price' => 6000,
    'gst_rate' => 1200] + Products::BLANK);
$today = Clock::today();
[$soon, $late] = [Clock::addDays($today, 20), Clock::addDays($today, 400)];
foreach ([['LATE', $late], ['SOON', $soon]] as [$batchNo, $expiry]) {
    Purchases::record($db, $actor, 'Supplier', "INV-$batchNo", $today, [['product_id' => $id, 'batch_no' => $batchNo,
        'expiry_date' => $expiry, 'quantity' => 5, 'purchase_price' => 6000]]);
}
$bill = static fn (int $quantity, string $token, int $total, string $mode = 'CASH', mixed $customer = null): array => [
    'lines' => [['product_id' => $id, 'quantity' => $quantity]], 'discount' => ['rate' => 1000],
    'expected_total' => $total, 'request_token' => $token, 'payment_mode' => $mode, 'bill_type' => '',
    'patient_no' => '', 'doctor_name' => '', 'prescription_ref' => '', 'customer' => $customer];
$draft = Billing::draft($db, [['product_id' => $id, 'quantity' => 6]], ['rate' => 1000]);
$check('the batch that expires first is sold first', [['SOON', 5], ['LATE', 1]],
    array_map(static fn (array $item): array => [$item['batch_no'], $item['quantity']], $draft['items']));
$check('total with discount and round off', [67200, 6720, 60500, 20],
    [$draft['subtotal'], $draft['discount'], $draft['total'], $draft['round_off']]);
$first = Billing::save($db, $actor, $bill(6, 'a', 60500));
$check('saving twice gives the same bill', $first, Billing::save($db, $actor, $bill(6, 'a', 60500)));
$check('a changed price is noticed', ValidationError::class,
    $error(static fn () => Billing::save($db, $actor, $bill(1, 'b', 99900))));
$check('more than the stock cannot be sold', ValidationError::class,
    $error(static fn () => Billing::save($db, $actor, $bill(5, 'c', 50400))));
$check('a failed bill takes no stock', 4, (int) $db->value('SELECT SUM(quantity_on_hand) FROM batches'));

// Credit, return and PIN
$credit = Billing::save($db, $actor, $bill(2, 'd', 20200, 'CREDIT',
    ['name' => 'Asha', 'phone' => '9876543210', 'address' => '', 'confirmed' => false]));
$check('a credit bill is due', 20200, Payments::balance($db, $credit)['due']);
$check('bill numbers follow each other', Billing::financialYear($today) . '/00002', Billing::get($db, $credit)['bill_no']);
$items = Billing::items($db, $first);
$quantities = array_column($items, 'quantity', 'id');
$check('a wrong PIN stops the return', PinError::class,
    $error(static fn () => Returns::record($db, $actor, $first, $quantities, '0000', 'not needed')));
$check('a full return gives the whole bill back', 60500,
    Returns::record($db, $actor, $first, $quantities, '4821', 'not needed'));
$check('returned stock is back', 8, (int) $db->value('SELECT SUM(quantity_on_hand) FROM batches'));
$check('nothing can be returned twice', ValidationError::class,
    $error(static fn () => Returns::record($db, $actor, $first, $quantities, '4821', 'again')));

// Backup and restore
$backup = Backup::createManual($db, $actor);
Stock::adjust($db, $actor, $items[0]['batch_id'], 1, '4821', 'counted');
unset($db);
Backup::restore($store, $actor, $backup, '4821', 'test');
$check('a restore brings the stock back', 8, (int) $store->db()->value('SELECT SUM(quantity_on_hand) FROM batches'));
$check('the data before the restore is kept', 1, count(array_filter(Backup::all(),
    static fn (array $item): bool => $item['kind'] === 'before-restore')));

// Branches: separate data and staff, single shared admin and PIN
$palwalDb = $store->db();
Users::create($palwalDb, $actor, 'palwal_staff', 'palwal-pass', 'STAFF');
unset($store, $palwalDb);

$jasola = new Store('jasola');
$jasolaDb = $jasola->db();
$check('second branch is ready without repeating setup', true, Users::isSetupDone($jasolaDb));
$check('second branch starts with its own empty products', 0, (int) $jasolaDb->value('SELECT COUNT(*) FROM products'));
$check('shared admin can log in to second branch', 'ADMIN',
    Users::authenticate($jasolaDb, 'owner', 'correct-horse')['role'] ?? null);
$check('palwal staff cannot log in to jasola', null,
    Users::authenticate($jasolaDb, 'palwal_staff', 'palwal-pass'));

Users::create($jasolaDb, $actor, 'jasola_staff', 'jasola-pass', 'STAFF');
$palwal = new Store('palwal');
$check('jasola staff cannot log in to palwal', null,
    Users::authenticate($palwal->db(), 'jasola_staff', 'jasola-pass'));

// Admin PIN and password changes sync across branches
Pin::change($jasolaDb, $actor, '4821', '9513');
$check('old PIN is rejected on palwal after change on jasola', PinError::class,
    $error(static fn () => Pin::verify($palwal->db(), '4821')));
Pin::verify($palwal->db(), '9513');
$ownerIdJasola = (int) $jasolaDb->value("SELECT id FROM users WHERE username = 'owner'");
Users::update($jasolaDb, $actor, $ownerIdJasola, 'ADMIN', true, 'new-horse-pass');
unset($palwal);
$palwal = new Store('palwal');
$check('updated admin password works on palwal too', 'ADMIN',
    Users::authenticate($palwal->db(), 'owner', 'new-horse-pass')['role'] ?? null);

// Session isolation: staff stay bound to their branch; admin works on both
$_SESSION = [];
$palwalStaff = Users::authenticate($palwal->db(), 'palwal_staff', 'palwal-pass');
$_SESSION = ['user_id' => $palwalStaff['id'], 'username' => $palwalStaff['username'],
    'role' => $palwalStaff['role'], 'branch' => 'palwal',
    'credential' => hash('sha256', $palwalStaff['password_hash'])];
Web::loadUser($palwal->db(), 'palwal');
$check('palwal staff session works on palwal', 'palwal_staff', Web::user()['username'] ?? null);
Web::loadUser($jasolaDb, 'jasola');
$check('palwal staff session is blocked on jasola', null, Web::user());

$adminJasola = Users::authenticate($jasolaDb, 'owner', 'new-horse-pass');
$_SESSION = ['user_id' => $adminJasola['id'], 'username' => $adminJasola['username'],
    'role' => $adminJasola['role'], 'branch' => 'jasola',
    'credential' => hash('sha256', $adminJasola['password_hash'])];
Web::loadUser($palwal->db(), 'palwal');
$check('shared admin session works on palwal too', 'owner', Web::user()['username'] ?? null);

// Bill PDF and Word (.docx) downloads
$doc = BillDocument::load($palwal->db(), $first);
$pdfFile = "$folder/bill.pdf";
$docxFile = "$folder/bill.docx";
BillDocument::writePdf($doc, $pdfFile);
BillDocument::writeWord($doc, $docxFile);
$pdfBytes = (string) file_get_contents($pdfFile);
$check('bill PDF starts with PDF header and ends with EOF', true,
    str_starts_with($pdfBytes, '%PDF-1.4') && str_contains($pdfBytes, '%%EOF') && str_contains($pdfBytes, 'Paracetamol'));
$zip = new ZipArchive();
$zipOk = $zip->open($docxFile) === true;
$docXml = $zipOk ? (string) $zip->getFromName('word/document.xml') : '';
if ($zipOk) {
    $zip->close();
}
$check('bill Word document contains valid XML with medicine name', true,
    $zipOk && str_contains($docXml, 'Paracetamol') && str_contains($docXml, $doc['bill']['bill_no']));
$_GET['format'] = 'csv';
$check('non-PDF/Word bill download format is rejected', ValidationError::class,
    $error(static fn () => Bills::download($palwal->db(), $first)));
$_GET = [];

unset($palwal, $jasola, $jasolaDb);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
foreach ($files as $file) {
    $file->isDir() ? @rmdir((string) $file) : @unlink((string) $file);
}
@rmdir($folder);
echo $failed ? "$failed of $count checks failed\n" : "All $count checks passed\n";
exit($failed ? 1 : 0);
