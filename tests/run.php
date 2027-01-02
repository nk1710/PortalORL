<?php
/** Checks the most important rules with a temporary database: php tests/run.php */
declare(strict_types=1);

use MedCare\Actor;
use MedCare\App;
use MedCare\AppError;
use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\HttpError;
use MedCare\PinError;
use MedCare\Routes\Bills;
use MedCare\Services\Alerts;
use MedCare\Services\Audit;
use MedCare\Services\Backup;
use MedCare\Services\BillDocument;
use MedCare\Services\Billing;
use MedCare\Services\BillLink;
use MedCare\Services\BillRequests;
use MedCare\Services\CashBook;
use MedCare\Services\ExcelImport;
use MedCare\Services\ImportPlan;
use MedCare\Services\ImportRows;
use MedCare\Services\Payments;
use MedCare\Services\MedicineRequests;
use MedCare\Services\Pin;
use MedCare\Services\Products;
use MedCare\Services\Purchases;
use MedCare\Services\ReportPdf;
use MedCare\Services\Reports;
use MedCare\Services\Returns;
use MedCare\Services\Settings;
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

// Loose tablets: a strip of 8 for 120 rupees
$check('tablets per strip are suggested', [10, 10, 15, 8, null, null, null],
    array_map(Units::guessPackUnits(...), ['10 tablets', "10's", '1x15', '8', '100 ml', '', '10x10']));
$stripId = Products::create($db, $actor, ['name' => 'Azithro', 'mrp' => 12000, 'purchase_price' => 8000,
    'gst_rate' => 1200] + Products::BLANK);
Purchases::record($db, $actor, 'Supplier', 'INV-STRIP', $today, [['product_id' => $stripId, 'batch_no' => 'S1',
    'expiry_date' => $late, 'quantity' => 5, 'purchase_price' => 8000]]);
$stripStock = static fn (): array => array_values($db->row(
    'SELECT quantity_on_hand, loose_quantity FROM batches WHERE product_id = ?', [$stripId]));
$stripBill = static fn (array $line, string $token, int $total): array => ['lines' => [['product_id' => $stripId]
    + $line], 'discount' => []] + $bill(1, $token, $total);
$check('loose tablets need the number per strip', ValidationError::class, $error(static fn () =>
    Billing::draft($db, [['product_id' => $stripId, 'quantity' => 1, 'loose' => 3]], [])));
$check('a wrong number is not accepted', ValidationError::class, $error(static fn () =>
    Billing::draft($db, [['product_id' => $stripId, 'loose' => 3, 'units_per_pack' => 0]], [])));
$mixed = Billing::save($db, $actor, $stripBill(['quantity' => 1, 'loose' => 3, 'units_per_pack' => 8], 'e', 16500));
$check('1 strip and 3 tablets cost 165', 16500, Billing::get($db, $mixed)['total']);
$check('a strip is opened for loose tablets', [3, 5], $stripStock());
$check('the number is remembered', 8, Products::get($db, $stripId)['units_per_pack']);
$check('a later answer does not change it', 4500,
    Billing::draft($db, [['product_id' => $stripId, 'loose' => 3, 'units_per_pack' => 3]], [])['total']);
$check('profit of loose tablets uses their share of the cost', 16500 - 8000 - 3000,
    (int) $db->value('SELECT SUM(s.amount - s.cost) FROM sales_lines s JOIN batches b ON b.id = s.batch_id '
        . 'WHERE b.product_id = ?', [$stripId]));
$check('opened strips are used first', [3, 1], (static function () use ($db, $actor, $stripBill, $stripStock): array {
    Billing::save($db, $actor, $stripBill(['loose' => 4], 'f', 6000));
    return $stripStock();
})());
$check('a strip cannot come from loose tablets', ValidationError::class, $error(static fn () =>
    Billing::draft($db, [['product_id' => $stripId, 'quantity' => 4]], [])));
$check('all tablets can be sold', 37500,
    Billing::draft($db, [['product_id' => $stripId, 'quantity' => 2, 'loose' => 9]], [])['total']);
$check('but not one more', ValidationError::class, $error(static fn () =>
    Billing::draft($db, [['product_id' => $stripId, 'quantity' => 2, 'loose' => 10]], [])));
$looseItem = array_column(Billing::items($db, $mixed), null, 'pack_units')[8];
$check('the bill shows the price of one tablet', ['Azithro (loose)', 3, 1500, 4500],
    [$looseItem['label'], $looseItem['quantity'], $looseItem['shown_rate'], $looseItem['gross']]);
$check('returned tablets are refunded', 3000, Returns::record($db, $actor, $mixed, [$looseItem['id'] => 2], '4821', 'test'));
$check('returned tablets are loose stock', [3, 3], $stripStock());
$check('stock value includes loose tablets', 3 * 12000 + 4500, (int) $db->value(
    'SELECT v.mrp_value FROM batch_values v JOIN batches b ON b.id = v.batch_id WHERE b.product_id = ?', [$stripId]));
$stripBatch = (int) $db->value('SELECT id FROM batches WHERE product_id = ?', [$stripId]);
Stock::adjust($db, $actor, $stripBatch, 2, '4821', 'counted', 6);
$check('loose tablets can be corrected', [2, 6], $stripStock());
$check('15 tablets cost exactly as much as their strip', [10000, 667], [Units::share(10000, 15, 15), Units::share(10000, 1, 15)]);
foreach (Reports::all() as $key => $report) {
    $rows = ($report['load'])($db, $today, $today);
    $check("report $key runs", true, $rows !== [] || in_array($key, ['expiry', 'expenses', 'bank-deposits'], true));
    Reports::totals($report, $rows);
}

// Update of a database from before loose tablets
$oldFile = "$folder/old.db";
$oldDb = new PDO("sqlite:$oldFile");
$oldDb->exec('CREATE TABLE schema_version (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(__DIR__ . '/../app/MedCare/migrations/00[1-7]*.sql') as $sql) {
    $oldDb->exec((string) file_get_contents($sql));
    $oldDb->exec('INSERT INTO schema_version VALUES (' . (int) basename($sql) . ", '')");
}
$oldDb->exec("
    INSERT INTO settings (key, value) VALUES ('store_name', '\"ORL International Hospital - Palwal\"');
    INSERT INTO users (username, password_hash, role, created_at) VALUES ('u', 'x', 'ADMIN', '');
    INSERT INTO products (name, mrp, created_at) VALUES ('Old', 1000, '');
    INSERT INTO batches (product_id, batch_no, loose_quantity, purchase_price) VALUES (1, 'B', 4, 600);
    INSERT INTO stock_ledger (batch_id, movement_type, quantity, created_at, created_by) VALUES (1, 'PURCHASE', 9, '', 1);
    INSERT INTO bills (bill_no, request_token, bill_date, subtotal, discount, gst_total, total, payment_mode, created_by)
        VALUES ('1', 't', '2026-01-01', 2000, 100, 0, 1900, 'CASH', 1);
    INSERT INTO bill_items (bill_id, batch_id, product_name, quantity, mrp, rate, discount, gst_rate, taxable_amount,
        gst_amount, amount, purchase_price) VALUES (1, 1, 'Old', 2, 1000, 1000, 100, 0, 1900, 0, 1900, 600);
    INSERT INTO returns (bill_id, refund_total, reason, created_at, created_by) VALUES (1, 950, 'r', '2026-01-02', 1);
    INSERT INTO return_items (return_id, bill_item_id, quantity, taxable_amount, gst_amount, amount)
        VALUES (1, 1, 1, 950, 0, 950);");
unset($oldDb);
$oldDb = new Db($oldFile);
$before = $oldDb->all('SELECT happened_at, quantity, amount, cost FROM sales_lines');
$oldDb->migrate();
$check('the update keeps old sales', $before, $oldDb->all('SELECT happened_at, quantity, amount, cost FROM sales_lines'));
$check('the update keeps the stock and the noted loose units', [9, 4, 9, 4], array_values($oldDb->row(
    'SELECT quantity_on_hand, loose_quantity, (SELECT SUM(quantity) FROM stock_ledger), '
    . '(SELECT SUM(loose) FROM stock_ledger) FROM batches')));
$check('the update keeps users, and knows that old refunds were cash', ['u', 'ADMIN', 'CASH', null], [
    ...array_values($oldDb->row('SELECT username, role FROM users')), $oldDb->value('SELECT refund_mode FROM returns'),
    $oldDb->value('SELECT cancelled_at FROM bills')]);
$check('the updated database is healthy', true, $oldDb->isHealthy());
$check('the store name is now the pharmacy', 'ORL International Pharmacy - Palwal', Settings::get($oldDb, 'store_name'));
unset($oldDb);

// Backup and restore
$backup = Backup::createManual($db, $actor);
Stock::adjust($db, $actor, $items[0]['batch_id'], 1, '4821', 'counted');
unset($db, $stripStock);
Backup::restore($store, $actor, $backup, '4821', 'test');
$check('a restore brings the stock back', 10, (int) $store->db()->value('SELECT SUM(quantity_on_hand) FROM batches'));
$check('and the loose tablets', 6, (int) $store->db()->value('SELECT SUM(loose_quantity) FROM batches'));
$check('the data before the restore is kept', 1, count(array_filter(Backup::all(),
    static fn (array $item): bool => $item['kind'] === 'before-restore')));

// A fresh start keeps only users, PIN and settings, and can be undone
Settings::save($store->db(), 'gst_number', '06ABCDE1234F1Z5');
$filledTables = static fn (): array => array_values(array_filter(array_column($store->db()->all(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name'),
    static fn (string $table): bool => $store->db()->row("SELECT 1 FROM $table") !== null));
$users = $store->db()->all('SELECT * FROM users');
$billCount = (int) $store->db()->value('SELECT COUNT(*) FROM bills');
$check('a fresh start needs the name of the branch', ValidationError::class,
    $error(static fn () => Backup::startEmpty($store, $actor, 'CR Park', '4821')));
$check('a fresh start needs the PIN', PinError::class, $error(static fn () => Backup::startEmpty($store, $actor, 'Palwal', '0000')));
$check('a refused fresh start deletes nothing', $billCount, (int) $store->db()->value('SELECT COUNT(*) FROM bills'));
Backup::startEmpty($store, $actor, ' palwal ', '4821');
$check('after a fresh start only these tables have data',
    ['admin_pin', 'audit_log', 'schedule_rules', 'schema_version', 'settings', 'users'], $filledTables());
$check('the old audit log is gone', ['START_EMPTY'], array_column($store->db()->all('SELECT action FROM audit_log'), 'action'));
$check('users and store details stay', [$users, '06ABCDE1234F1Z5'],
    [$store->db()->all('SELECT * FROM users'), Settings::get($store->db(), 'gst_number')]);
$check('the emptied database is healthy', true, $store->db()->isHealthy());
$beforeEmpty = array_values(array_filter(Backup::all(), static fn (array $item): bool => $item['kind'] === 'before-empty'));
Backup::restore($store, $actor, $beforeEmpty[0]['name'], '4821', 'undo');
$check('a fresh start can be undone', $billCount, (int) $store->db()->value('SELECT COUNT(*) FROM bills'));

// Branches: separate data and staff, single shared admin and PIN
$check('the three locations', ['Palwal', 'Arjun Nagar', 'CR Park'], array_values(Branches::ALL));
$check('every location has an address the router accepts', [], preg_grep('/^[a-z]+$/D', array_keys(Branches::ALL), PREG_GREP_INVERT));
foreach (Branches::ALL as $slug => $label) {
    foreach (['logo.png', 'icon.ico', 'header.jpg', 'footer.jpg', 'pin.jpg', 'phone.jpg'] as $image) {
        $check("$label has $image", true, is_file(__DIR__ . '/../assets/img/' . Branches::brand($slug) . "/$image"));
    }
}
$check('Palwal is the pharmacy, the others are the clinic', ['ORL International Pharmacy', 'ORL International Clinic',
    'ORL International Clinic'], array_map(Branches::company(...), array_keys(Branches::ALL)));
$palwalDb = $store->db();
Users::create($palwalDb, $actor, 'palwal_staff', 'palwal-pass', 'STAFF');
unset($store, $palwalDb);

$arjun = new Store('arjunnagar');
$arjunDb = $arjun->db();
$check('a branch prints its own address and phone', [true, '9311449825'],
    [str_contains(Settings::get($arjunDb, 'store_address'), 'Arjun Nagar'), Settings::get($arjunDb, 'store_phone')]);
$check('second branch is ready without repeating setup', true, Users::isSetupDone($arjunDb));
$check('second branch starts with its own empty products', 0, (int) $arjunDb->value('SELECT COUNT(*) FROM products'));
$check('shared admin can log in to second branch', 'ADMIN',
    Users::authenticate($arjunDb, 'owner', 'correct-horse')['role'] ?? null);
$check('palwal staff cannot log in to arjun nagar', null,
    Users::authenticate($arjunDb, 'palwal_staff', 'palwal-pass'));

Users::create($arjunDb, $actor, 'arjun_staff', 'arjun-pass', 'STAFF');
$palwal = new Store('palwal');
$check('arjun nagar staff cannot log in to palwal', null,
    Users::authenticate($palwal->db(), 'arjun_staff', 'arjun-pass'));

// Admin PIN and password changes sync across branches
Pin::change($arjunDb, $actor, '4821', '9513');
$check('old PIN is rejected on palwal after change on arjun nagar', PinError::class,
    $error(static fn () => Pin::verify($palwal->db(), '4821')));
Pin::verify($palwal->db(), '9513');
$ownerIdArjun = (int) $arjunDb->value("SELECT id FROM users WHERE username = 'owner'");
Users::update($arjunDb, $actor, $ownerIdArjun, 'ADMIN', true, 'new-horse-pass');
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
Web::loadUser($arjunDb, 'arjunnagar');
$check('palwal staff session is blocked on arjun nagar', null, Web::user());

$adminArjun = Users::authenticate($arjunDb, 'owner', 'new-horse-pass');
$_SESSION = ['user_id' => $adminArjun['id'], 'username' => $adminArjun['username'],
    'role' => $adminArjun['role'], 'branch' => 'arjunnagar',
    'credential' => hash('sha256', $adminArjun['password_hash'])];
Web::loadUser($palwal->db(), 'palwal');
$check('shared admin session works on palwal too', 'owner', Web::user()['username'] ?? null);

// Excel import of packs and loose tablets, and a second import with a new count
$basis = ['sale' => false, 'purchase' => false];
$import = static function (string $quantity) use ($arjunDb, $actor, $folder, $late, $basis): array {
    $csv = "$folder/stock.csv";
    file_put_contents($csv, "Medicine Name,MRP,Purchase Price,Quantity,Batch No,Expiry Date\nCrocin,50,30,$quantity,C1,$late\n");
    $sheet = ImportRows::readFile($csv);
    $mapping = ['name' => 0, 'mrp' => 1, 'purchase_price' => 2, 'quantity' => 3, 'batch_no' => 4, 'expiry_date' => 5];
    $digest = ImportPlan::build($arjunDb, $sheet, $mapping, $basis)->digest();
    ExcelImport::apply($arjunDb, $actor, $sheet, $mapping, $basis, $digest, 'stock.csv', '9513', 'test');
    return array_values($arjunDb->row("SELECT quantity_on_hand, loose_quantity FROM batches WHERE batch_no = 'C1'"));
};
$check('loose tablets are imported', [13, 3], $import('13 + {3}'));
$check('a second import corrects both counts', [12, 7], $import('12 + {7}'));

// Bill PDF and Word (.docx) downloads
$doc = BillDocument::load($palwal->db(), $first);
$pdfFile = "$folder/bill.pdf";
$docxFile = "$folder/bill.docx";
BillDocument::writePdf($doc, $pdfFile);
BillDocument::writeWord($doc, $docxFile);
$pdfBytes = (string) file_get_contents($pdfFile);
$check('bill PDF starts with PDF header and ends with EOF', true,
    str_starts_with($pdfBytes, '%PDF-1.4') && str_contains($pdfBytes, '%%EOF') && str_contains($pdfBytes, 'Paracetamol'));
$check('the phone is written as on the letterhead', '+91 - 7428 122 152', BillDocument::phone('7428122152'));
$zip = new ZipArchive();
$zipOk = $zip->open($docxFile) === true;
$docXml = $zipOk ? (string) $zip->getFromName('word/document.xml') : '';
if ($zipOk) {
    $zip->close();
}
$check('bill Word document contains valid XML with medicine name', true,
    $zipOk && str_contains($docXml, 'Paracetamol') && str_contains($docXml, $doc['bill']['bill_no']));
// A bill also says what came back
$returnDoc = static function (array $lines, int $quantity) use ($doc, $folder): array {
    $bill = ['total' => 20000, 'cancelled_at' => null] + $doc['bill'];
    $document = ['bill' => $bill, 'returns' => Returns::summary($bill, [['quantity' => $quantity]], $lines)] + $doc;
    BillDocument::writePdf($document, "$folder/returned.pdf");
    BillDocument::writeWord($document, "$folder/returned.docx");
    $zip = new ZipArchive();
    $zip->open("$folder/returned.docx");
    $word = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    $pdf = (string) file_get_contents("$folder/returned.pdf");
    return [$document['returns'], array_map(static fn (string $text): array => [
        $text !== '' && str_contains($pdf, $text), $text !== '' && str_contains($word, $text)], ['Returned medicines', $document['returns']['status'], 'Zinc']), $pdf, $word];
};
$line = ['id' => 1, 'created_at' => '2026-12-14 10:00:00', 'refund_total' => 9000, 'cash_refund' => 9000,
    'refund_mode' => 'UPI', 'product_name' => 'Zinc', 'pack_units' => 1, 'batch_no' => 'Z1', 'quantity' => 1, 'amount' => 4525];
[$summary, $found, , $word] = $returnDoc([$line, ['amount' => 4500] + $line], 5);
$check('the refund of a return with two medicines counts once', [['Returned (rounded)', -9000],
    ['Bill total after return', 11000], ['Money given back by UPI', 9000]], $summary['totals']);
$check('PDF and Word show a part return', ['PARTLY RETURNED', array_fill(0, 3, [true, true]), true],
    [$summary['status'], $found, simplexml_load_string($word) !== false]);
[$summary, , $pdf] = $returnDoc(array_fill(0, 80, $line), 80);
$check('a full return continues on the next pages', ['RETURNED', true],
    [$summary['status'], str_contains($pdf, '/Count 4') || str_contains($pdf, '/Count 3')]);
[$summary, , $pdf, $word] = $returnDoc([], 5);
$check('a bill without returns does not mention them', ['', false, false],
    [$summary['status'], str_contains($pdf, 'Returned'), str_contains($word, 'Returned')]);
$_GET['format'] = 'csv';
$check('non-PDF/Word bill download format is rejected', ValidationError::class,
    $error(static fn () => Bills::download($palwal->db(), $first)));
$_GET = [];

// Requests of staff, decided by a manager
Branches::setCurrent('arjunnagar');
Users::create($arjunDb, $actor, 'boss', 'boss-pass-1', 'MANAGER');
$user = static fn (string $name): array => $arjunDb->row('SELECT * FROM users WHERE username = ?', [$name]);
[$staff, $boss] = array_map(static fn (string $name): Actor => new Actor($user($name)['id'], $name), ['arjun_staff', 'boss']);
$check('a manager has the rights of a manager only', [true, false], (static function () use ($arjunDb, $user): array {
    Web::loadUser($arjunDb, 'arjunnagar');
    $_SESSION = ['user_id' => $user('boss')['id'], 'username' => 'boss', 'role' => 'MANAGER', 'branch' => 'arjunnagar',
        'credential' => hash('sha256', $user('boss')['password_hash'])];
    Web::loadUser($arjunDb, 'arjunnagar');
    return [Web::isManager(), Web::isAdmin()];
})());
$syrup = Products::create($arjunDb, $staff, ['name' => 'Syrup', 'mrp' => 10000, 'purchase_price' => 6000,
    'gst_rate' => 500] + Products::BLANK);
Purchases::record($arjunDb, $staff, 'Supplier', 'SYR', $today, [['product_id' => $syrup, 'batch_no' => 'SY',
    'expiry_date' => $late, 'quantity' => 20, 'purchase_price' => 6000]]);
$sell = static fn (int $quantity, string $token, string $mode): int => Billing::save($arjunDb, $staff,
    ['lines' => [['product_id' => $syrup, 'quantity' => $quantity]], 'discount' => []]
    + $bill(1, $token, 10000 * $quantity, $mode));
$stock = static fn (): int => (int) $arjunDb->value('SELECT quantity_on_hand FROM batches WHERE product_id = ?', [$syrup]);
$money = static fn (): array => array_slice(array_values(CashBook::collection($arjunDb, $today, $today, 'all')[0]), 1, 4);
[$wrong, $typo, $part] = [$sell(3, 'q1', 'CASH'), $sell(1, 'q2', 'CASH'), $sell(4, 'q3', 'UPI')];
$check('money by mode', [40000, 40000, 0, 80000], $money());
Alerts::load($arjunDb, $user('owner'));
Alerts::load($arjunDb, $user('boss'));
Alerts::load($arjunDb, $user('arjun_staff'));
$input = ['payment_mode' => 'UPI', 'bill_type' => 'OPD', 'patient_no' => 'P-7', 'doctor_name' => '', 'prescription_ref' => ''];
$check('staff only ask', [null, 'CASH'], [BillRequests::submit($arjunDb, $staff, false, $typo, BillRequests::DETAILS,
    $input, 'paid by UPI'), Billing::get($arjunDb, $typo)['payment_mode']]);
$check('one request at a time', ValidationError::class, $error(static fn () => BillRequests::submit($arjunDb, $staff,
    false, $typo, BillRequests::CANCEL, ['refund_mode' => 'CASH'], 'again')));
$news = static fn (string $name): array => array_column(Alerts::load($arjunDb, $user($name))['items'], 'title');
$check('admin and manager get the popup, the asking person does not', [['New bill request'], ['New bill request'], []],
    [$news('owner'), $news('boss'), $news('arjun_staff')]);
Alerts::markSeen($arjunDb, $user('owner'), Alerts::load($arjunDb, $user('owner'))['seen']);
$check('it is shown once', [], $news('owner'));
BillRequests::approve($arjunDb, $boss, (int) BillRequests::pendingFor($arjunDb, $typo)['id']);
$check('approval changes the bill and its payment', ['UPI', 'P-7', [30000, 50000, 0, 80000]],
    [Billing::get($arjunDb, $typo)['payment_mode'], Billing::get($arjunDb, $typo)['patient_no'], $money()]);
$check('staff see the answer', ['Bill request approved'], $news('arjun_staff'));
$check('the admin sees what the manager did', ['Bill request approved', 'Update bill'], (static function () use ($news): array {
    $titles = $news('owner');
    sort($titles);
    return $titles;
})());
BillRequests::submit($arjunDb, $staff, false, $wrong, BillRequests::CANCEL, ['refund_mode' => 'CASH'], 'wrong medicine');
$wrongRequest = (int) BillRequests::pendingFor($arjunDb, $wrong)['id'];
$check('a rejection needs a reason', ValidationError::class,
    $error(static fn () => BillRequests::reject($arjunDb, $boss, $wrongRequest, '')));
$check('cancelling gives all money back', 30000, BillRequests::approve($arjunDb, $boss, $wrongRequest));
$check('stock and cash are as if the bill did not exist', [15, [0, 50000, 0, 50000]], [$stock(), $money()]);
$check('a decided request stays decided', ValidationError::class,
    $error(static fn () => BillRequests::reject($arjunDb, $boss, $wrongRequest, 'too late')));
$check('a cancelled bill stays cancelled', ValidationError::class, $error(static fn () => BillRequests::submit($arjunDb,
    $boss, true, $wrong, BillRequests::DETAILS, $input, 'no')));
$partItem = Billing::items($arjunDb, $part)[0]['id'];
$check('a manager returns without asking', 10000, BillRequests::submit($arjunDb, $boss, true, $part, BillRequests::RETURN,
    ['quantities' => [$partItem => 1], 'refund_mode' => 'CASH'], 'not needed'));
$check('too much cannot be returned', ValidationError::class, $error(static fn () => BillRequests::submit($arjunDb,
    $staff, false, $part, BillRequests::RETURN, ['quantities' => [$partItem => 4], 'refund_mode' => 'CASH'], 'all')));

// Changes of medicines: PIN, popup and list
$seeAll = static function () use ($arjunDb, $user): void {
    foreach (['owner', 'boss', 'arjun_staff'] as $name) {
        Alerts::markSeen($arjunDb, $user($name), Alerts::load($arjunDb, $user($name))['seen']);
    }
};
$seeAll();
$drops = Products::create($arjunDb, $boss, ['name' => 'Drops'] + Products::BLANK);
Purchases::record($arjunDb, $staff, 'Supplier', 'DRO', $today, [['product_id' => $drops, 'batch_no' => 'DR',
    'expiry_date' => $late, 'quantity' => 5, 'purchase_price' => 3000]]);
$check('a manager hears of no changes of managers', [], $news('boss'));
$seeAll();
$dropsData = ['name' => 'Ear drops', 'company' => 'Cipla', 'mrp' => 5000, 'purchase_price' => 4250,
    'selling_price' => 5000] + Products::BLANK;
$check('unknown prices need no PIN', true, Products::update($arjunDb, $staff, $drops, $dropsData, updateBatches: true));
$dropsBatch = static fn (): array => Stock::batchesOf($arjunDb, $drops)[0];
$check('the stock follows them but keeps its known cost', [5000, 5000, null, 3000],
    [$dropsBatch()['list_mrp'], $dropsBatch()['rate'], $dropsBatch()['mrp'], $dropsBatch()['purchase_price']]);
$check('a known price needs the PIN', [PinError::class, PinError::class, ValidationError::class], [
    $error(static fn () => Products::update($arjunDb, $staff, $drops, ['mrp' => 6000] + $dropsData, '', 'new price')),
    $error(static fn () => Products::update($arjunDb, $staff, $drops, ['mrp' => null, 'selling_price' => null] + $dropsData,
        '', 'no price')),
    $error(static fn () => Products::update($arjunDb, $staff, $drops, ['gst_rate' => 1200] + $dropsData))]);
$check('unknown prices', [['purchase_price', 'mrp', 'selling_price'], ['purchase_price'], ['purchase_price'], ['mrp'], []], [
    Products::unknownPrices(Products::BLANK, 0), Products::unknownPrices(Products::BLANK, 1),
    Products::unknownPrices(['mrp' => 5000] + Products::BLANK, 0),
    Products::unknownPrices(['selling_price' => 5000, 'purchase_price' => 4000] + Products::BLANK, 0),
    Products::unknownPrices($dropsData, 0)]);
$alert = Alerts::load($arjunDb, $user('boss'))['items'];
$check('the manager gets what staff changed', [1, 'Medicine changed', true,
    'medicine: Ear drops, name: Drops → Ear drops, company: – → Cipla, mrp: – → 50.00, purchase price: – → 42.50, '
    . 'selling price: – → 50.00', true], [count($alert), $alert[0]['title'], str_starts_with($alert[0]['who'], 'arjun_staff'),
    $alert[0]['text'], str_ends_with($alert[0]['url'], "/medicines/$drops")]);
$check('the admin gets it too, the staff not', [['Medicine changed'], []], [$news('owner'), $news('arjun_staff')]);
$seeAll();
$arjunDb->run('UPDATE batches SET expiry_date = NULL WHERE product_id = ?', [$drops]);
Stock::setExpiry($arjunDb, $staff, $dropsBatch()['id'], $late);
$alert = Alerts::load($arjunDb, $user('boss'))['items'];
$check('an expiry date leads to the medicine', ['Expiry date added', true, true],
    [$alert[0]['title'], str_contains($alert[0]['text'], 'expiry date: – → ' . Clock::displayDate($late)), str_ends_with($alert[0]['url'], "/medicines/$drops")]);
$seeAll();
Products::update($arjunDb, $boss, $drops, ['company' => '', 'schedule_type' => 'H'] + $dropsData);
Products::update($arjunDb, $boss, $drops, ['company' => ''] + $dropsData);
$check('the admin also hears of managers', [[], ['Medicine changed', 'Medicine changed']], [$news('boss'), $news('owner')]);
[$sql, $params] = Audit::medicineChanges('ear');
$check('all changes stay in a list', [['boss', 'MANAGER', 'Ear drops', ['schedule type: H → –'],
    ['medicine: Ear drops', 'company: Cipla → –', 'schedule type: – → H']],
    ['arjun_staff', 'SET_EXPIRY'], 'UPDATE', 'CREATE'], (static function (array $rows): array {
        [$last, $before, $expiry, $update, $create] = $rows;
        return [[$last['username'], $last['role'], $last['medicine'], Audit::describe($last, 'medicine'),
            Audit::describe($before)],
            [$expiry['username'], $expiry['action']], $update['action'], $create['action']];
    })($arjunDb->all($sql, $params)));
$check('only managers open the list, staff may edit', [HttpError::class, 200, 200], array_map(
    static function (array $case) use ($arjunDb, $user): int|string {
        [$name, $path] = $case;
        $_SESSION = ['user_id' => $user($name)['id'], 'username' => $name, 'role' => $user($name)['role'],
            'branch' => 'arjunnagar', 'credential' => hash('sha256', $user($name)['password_hash'])];
        Web::loadUser($arjunDb, 'arjunnagar');
        try {
            return (new ReflectionMethod(App::class, 'dispatch'))->invoke(null, new Store('arjunnagar'), $path)->status;
        } catch (HttpError $error) {
            return $error::class;
        }
    }, [['arjun_staff', '/medicines/changes'], ['boss', '/medicines/changes'], ['arjun_staff', "/medicines/$drops/edit"]]));

// Staff only ask for changes of medicines, and a manager or an admin approves them
$visit = static function (string $name, string $path, ?array $post = null) use ($arjunDb, $user): array {
    $_SESSION = ['user_id' => $user($name)['id'], 'username' => $name, 'role' => $user($name)['role'],
        'branch' => 'arjunnagar', 'credential' => hash('sha256', $user($name)['password_hash']), 'csrf_token' => 'token'];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $_POST = $post === null ? [] : $post + ['csrf_token' => 'token'];
    Web::loadUser($arjunDb, 'arjunnagar');
    try {
        $response = (new ReflectionMethod(App::class, 'dispatch'))->invoke(null, new Store('arjunnagar'), $path);
        return [$response->status, $response->body, array_column(Web::takeMessages(), 1)];
    } catch (HttpError $error) {
        return [$error->status, '', []];
    } finally {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
    }
};
$seeAll();
$saved = static fn (): array => Products::get($arjunDb, $drops);
$fields = static fn (array $change): array => $change + array_intersect_key($saved(), Products::BLANK);
$lastRequest = static fn (): int => (int) $arjunDb->value('SELECT MAX(id) FROM medicine_requests');
$before = $saved();
$answer = $visit('arjun_staff', "/medicines/$drops/edit", ['name' => 'Ear drops', 'company' => 'Cipla', 'pack_size' => '10 ml',
    'mrp' => '99', 'purchase_price' => '42.50', 'selling_price' => '50', 'units_per_pack' => '1', 'unit' => 'Unit', 'active' => 'on']);
$check('staff: the change is only asked for', [303, true, $before, 1],
    [$answer[0], str_contains($answer[2][0], 'only when the manager or an admin approves'), $saved(), MedicineRequests::countPending($arjunDb)]);
$first = $lastRequest();
$check('the MRP of staff is ignored, and refused when sent to the service', ['{"old":{"company":"","pack_size":"","units_per_pack":null},'
    . '"new":{"company":"Cipla","pack_size":"10 ml","units_per_pack":1},"update_batches":false}', ValidationError::class],
    [$arjunDb->value('SELECT data FROM medicine_requests WHERE id = ?', [$first]),
    $error(static fn () => MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['mrp' => 9900])))]);
$check('popup: manager and admin, not the staff', [['Medicine change to approve'], ['Medicine change to approve'], []],
    [$news('boss'), $news('owner'), $news('arjun_staff')]);
$check('the manager reads what was asked', 'medicine: Ear drops, change: company: – → Cipla; pack size: – → 10 ml; tablets per strip: – → 1',
    Alerts::load($arjunDb, $user('boss'))['items'][0]['text']);
$check('asking twice, or for another value, is refused', [ValidationError::class, ValidationError::class], [
    $error(static fn () => MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['company' => 'Cipla']))),
    $error(static fn () => MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['company' => 'Sun'])))]);
MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['company' => 'Cipla', 'hsn_code' => '3004']));
$second = $lastRequest();
$check('only the rest is asked for', ['hsn code: – → 3004'], MedicineRequests::describe(
    MedicineRequests::pendingFor($arjunDb, $drops)[1]['data'], null));
$check('the pages show the lock and the waiting changes', [[true, true, true, false], [false, true, false, true]], array_map(
    static function (string $name) use ($visit, $drops): array {
        $page = $visit($name, "/medicines/$drops/edit")[1];
        return [str_contains($page, 'Only a manager or an admin can change the MRP'), str_contains($page, 'Waiting for approval, not changed yet'),
            str_contains($page, 'Send for approval'), str_contains($page, 'name="admin_pin"')];
    }, ['arjun_staff', 'boss']));
$check('staff cannot approve', [403, 2], [$visit('arjun_staff', "/requests/medicines/$first", ['decision' => 'approve'])[0],
    MedicineRequests::countPending($arjunDb)]);
$check('staff see the list without buttons, the manager with them', [[200, false, true], [200, true, true]], array_map(
    static function (string $name) use ($visit): array {
        [$status, $page] = $visit($name, '/requests/medicines');
        return [$status, str_contains($page, 'value="approve"'), str_contains($page, 'pack size: – → 10 ml')];
    }, ['arjun_staff', 'boss']));
$seeAll();
$answer = $visit('boss', "/requests/medicines/$first", ['decision' => 'approve']);
$check('approved by the manager: now it is changed', [['Approved. The medicine is changed.'], 'Cipla', '10 ml', '', 1, 5000],
    [$answer[2], ...array_values(array_intersect_key($saved(), array_flip(['company', 'pack_size', 'units_per_pack', 'hsn_code']))), $saved()['mrp']]);
$check('staff get the answer', ['Medicine change approved'], $news('arjun_staff'));
[$sql, $params] = Audit::medicineChanges('arjun_st');
$check('the list names both, also when searching for the staff', ['boss', true], (static fn (array $entry): array => [$entry['username'],
    in_array('requested by: arjun_staff', Audit::describe($entry), true)])($arjunDb->all($sql, $params)[0]));
$check('a rejection needs an answer', ValidationError::class, $error(static fn () => MedicineRequests::reject($arjunDb, $boss, $second, '')));
MedicineRequests::reject($arjunDb, $boss, $second, 'wrong code');
$check('rejected: nothing changed, and it stays decided', ['', ValidationError::class], [$saved()['hsn_code'],
    $error(static fn () => MedicineRequests::approve($arjunDb, $boss, $second))]);
$check('a known price needs a reason', ValidationError::class,
    $error(static fn () => MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['selling_price' => 4500]))));
MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['selling_price' => 4500]), 'new rate', true);
$price = $lastRequest();
$check('the approval of a known price needs the admin PIN', [PinError::class, 5000, true], [
    $error(static fn () => MedicineRequests::approve($arjunDb, $boss, $price)), $saved()['selling_price'],
    str_contains($visit('boss', '/requests/medicines')[1], 'name="admin_pin"')]);
MedicineRequests::approve($arjunDb, $boss, $price, '', '9513');
$check('with the PIN it also counts for the stock', [4500, 4500], [$saved()['selling_price'], $dropsBatch()['rate']]);
MedicineRequests::askForDetails($arjunDb, $staff, $drops, $fields(['company' => 'Sun']));
Products::update($arjunDb, $boss, $drops, $fields(['company' => 'Zydus']));
$check('a change in between is not overwritten', [ValidationError::class, 'Zydus'],
    [$error(static fn () => MedicineRequests::approve($arjunDb, $boss, $lastRequest())), $saved()['company']]);
MedicineRequests::reject($arjunDb, $boss, $lastRequest(), 'it is Zydus');
$arjunDb->run('UPDATE batches SET expiry_date = NULL WHERE product_id = ?', [$drops]);
$batchId = $dropsBatch()['id'];
$visit('arjun_staff', "/medicines/batches/$batchId/expiry", ['expiry_date' => $late]);
$check('the expiry date waits too', [null, ['batch no: DR', 'expiry date: – → ' . Clock::displayDate($late)], true], [$dropsBatch()['expiry_date'],
    MedicineRequests::describe(MedicineRequests::pendingFor($arjunDb, $drops)[0]['data'], 'DR'),
    str_contains($visit('arjun_staff', "/medicines/$drops")[1], 'Waiting for approval')]);
MedicineRequests::approve($arjunDb, $boss, $lastRequest());
$check('the expiry date after the approval', [$late, 0], [$dropsBatch()['expiry_date'], MedicineRequests::countPending($arjunDb)]);
$visit('boss', "/medicines/$drops/edit", ['name' => 'Ear drops', 'company' => 'Zydus', 'pack_size' => '10 ml', 'mrp' => '60',
    'purchase_price' => '42.50', 'selling_price' => '45', 'units_per_pack' => '1', 'unit' => 'Unit', 'active' => 'on',
    'admin_pin' => '9513', 'reason' => 'new MRP']);
$check('a manager changes the MRP at once with the PIN', 6000, $saved()['mrp']);

$nose = Products::create($arjunDb, $boss, ['name' => 'Nose drops'] + Products::BLANK);
$mrp = static fn (): ?int => Products::get($arjunDb, $nose)['mrp'];
$locked = static fn (): bool => str_contains($visit('arjun_staff', "/medicines/$nose/edit")[1], 'Only a manager or an admin can change the MRP');
$typed = static fn (string $mrp): array => ['name' => 'Nose drops', 'mrp' => $mrp, 'unit' => 'Unit', 'active' => 'on'];
$wasLocked = $locked();
$visit('arjun_staff', "/medicines/$nose/edit", $typed('80'));
$check('staff can fill in a missing MRP, which waits too', [false, null, ['mrp: – → 80.00']], [$wasLocked, $mrp(),
    MedicineRequests::describe(MedicineRequests::pendingFor($arjunDb, $nose)[0]['data'], null)]);
$visit('boss', '/requests/medicines/' . $lastRequest(), ['decision' => 'approve']);
$check('the manager approves it without the PIN, and then it is locked', [8000, true], [$mrp(), $locked()]);
$visit('arjun_staff', "/medicines/$nose/edit", $typed('95'));
$check('staff cannot change it any more', [8000, 0], [$mrp(), MedicineRequests::countPending($arjunDb)]);

// Expenses and cash taken to the bank
$spent = CashBook::add($arjunDb, $staff, CashBook::EXPENSES, ['entry_date' => $today, 'category' => 'Other',
    'description' => 'Bags', 'paid_to' => '', 'payment_mode' => 'CASH', 'amount' => 2500]);
CashBook::add($arjunDb, $staff, CashBook::EXPENSES, ['entry_date' => $today, 'category' => 'Other',
    'description' => 'Internet', 'paid_to' => '', 'payment_mode' => 'UPI', 'amount' => 90000]);
CashBook::add($arjunDb, $staff, CashBook::DEPOSITS, ['entry_date' => $today, 'bank' => 'Bank', 'reference' => '', 'amount' => 7000]);
$check('cash left counts cash only', -10000 - 2500 - 7000, CashBook::overview($arjunDb)['Today']['cash_left']);
CashBook::cancel($arjunDb, $boss, CashBook::EXPENSES, $spent, 'typed twice');
$check('a cancelled expense does not count', [-17000, 1], [CashBook::overview($arjunDb)['This month']['cash_left'],
    count((Reports::all()['expenses']['load'])($arjunDb, $today, $today))]);
$check('nothing is entered for the future', ValidationError::class, $error(static fn () => CashBook::add($arjunDb, $staff,
    CashBook::DEPOSITS, ['entry_date' => Clock::addDays($today, 1), 'bank' => '', 'reference' => '', 'amount' => 1])));
$check('proofs are recognised by their content', ['pdf', 'jpg', null],
    array_map(CashBook::proofType(...), ["%PDF-1.4\n", "\xFF\xD8\xFF\xE0....", '<?php echo 1;']));
$arjunDb->run("UPDATE payments SET created_at = '2026-11-29 10:00:00' WHERE bill_id = ?", [$typo]);
$arjunDb->run("UPDATE payments SET created_at = '2026-11-30 10:00:00' WHERE bill_id = ?", [$part]);
$check('a week starts on Monday', ['23-Nov-2026 to 29-Nov-2026', '30-Nov-2026 to 06-Dec-2026'],
    array_column(CashBook::collection($arjunDb, '2026-11-01', '2026-11-30', 'week'), 'period'));

// A bill for a sale of another day. On 1 April there is no earlier day in the financial year.
$yesterday = Clock::addDays($today, -1);
if (Billing::earliestDate() <= $yesterday) {
    $cashOf = static fn (string $day): int => (int) (CashBook::collection($arjunDb, $day, $day, 'all')[0]['cash'] ?? 0);
    $salesOf = static fn (string $day): int => Reports::summary($arjunDb, $day, $day)['net_sales'];
    $dated = static fn (Actor $actor, bool $isManager, string $token, ?string $date, string $reason = 'sold before the start',
        string $mode = 'CASH', mixed $customer = null): int => BillRequests::newBill($arjunDb, $actor, $isManager,
            ['lines' => [['product_id' => $syrup, 'quantity' => 1]], 'discount' => []] + $bill(1, $token, 10000, $mode, $customer),
            $date, $reason);
    $dateOf = static fn (int $id): string => Billing::get($arjunDb, $id)['bill_date'];
    $before = [$cashOf($today), $cashOf($yesterday), $salesOf($yesterday), $stock()];
    $old = $dated($boss, true, 'e1', $yesterday);
    $check('a manager dates a bill back, with its payment', ["$yesterday 00:00:00", Clock::displayDate($yesterday), 0, 10000, 10000, -1],
        [$dateOf($old), Clock::displayDatetime($dateOf($old)), $cashOf($today) - $before[0], $cashOf($yesterday) - $before[1],
            $salesOf($yesterday) - $before[2], $stock() - $before[3]]);
    $check('sending it twice gives the same bill', $old, $dated($boss, true, 'e1', $yesterday));
    $seeAll();
    $asked = $dated($staff, false, 'e2', $yesterday);
    $check('staff ask for the date', [$today, ['Bill date: ' . Clock::displayDate($today) . ' → ' . Clock::displayDate($yesterday)]],
        [substr($dateOf($asked), 0, 10), (static fn (array $request): array => BillRequests::describe($request['kind'],
            json_decode($request['data'], true)))(BillRequests::pendingFor($arjunDb, $asked))]);
    $check('staff sending it twice ask once', $asked, $dated($staff, false, 'e2', $yesterday));
    BillRequests::approve($arjunDb, $boss, (int) BillRequests::pendingFor($arjunDb, $asked)['id']);
    $check('the approved date counts', ["$yesterday 00:00:00", 20000], [$dateOf($asked), $cashOf($yesterday) - $before[1]]);
    $check('the admin sees old and new date', true, str_contains(implode(' ', array_column(Alerts::load($arjunDb,
        $user('owner'))['items'], 'text')), 'bill date: ' . Clock::displayDate($today) . ' → ' . Clock::displayDate($yesterday)));
    $bills = (int) $arjunDb->value('SELECT COUNT(*) FROM bills');
    $refused = static fn (string $date, string $reason = 'late'): string => $error(static fn () => $dated($boss, true,
        'e3', $date, $reason));
    $check('a date needs a reason, and is neither later nor very old', array_fill(0, 3, ValidationError::class),
        [$refused($yesterday, ''), $refused(Clock::addDays($today, 1)), $refused(Clock::addDays($today, -31))]);
    $check('then no bill is saved', $bills, (int) $arjunDb->value('SELECT COUNT(*) FROM bills'));
    $check('the date of today is no change', [$today, null], (static function (int $id) use ($arjunDb, $dateOf): array {
        return [substr($dateOf($id), 0, 10), BillRequests::pendingFor($arjunDb, $id)];
    })($dated($staff, false, 'e4', $today, '')));
    $credit = $dated($boss, true, 'e5', $yesterday, 'sold before the start', 'CREDIT',
        ['name' => 'Late Payer', 'phone' => '', 'address' => '', 'confirmed' => true]);
    $before = $cashOf($today);
    Payments::receive($arjunDb, $boss, $credit, 10000, 'CASH');
    $change = static fn (int $id, string $date): string => $error(static fn () => BillRequests::submit($arjunDb, $boss, true,
        $id, BillRequests::DETAILS, ['bill_date' => $date], 'wrong day'));
    $check('money received later keeps its day', [10000, 'none', 10000], [$cashOf($today) - $before, $change($credit, $today),
        $cashOf($today) - $before]);
    $arjunDb->run('UPDATE payments SET created_at = ? WHERE bill_id = ?', ["$yesterday 10:00:00", $credit]);
    $check('a bill is not later than its payment', [ValidationError::class, 'none'], [
        (static function () use ($arjunDb, $credit, $yesterday, $change, $today): string {
            $arjunDb->run('UPDATE bills SET bill_date = ? WHERE id = ?', ["$yesterday 00:00:00", $credit]);
            return $change($credit, $today);
        })(), $change($old, $today)]);
    $arjunDb->run('UPDATE bills SET bill_date = ? WHERE id = ?', [Clock::addDays(substr(Billing::financialYear($today), 0, 4) . '-04-01', -1)
        . ' 10:00:00', $old]);
    $check('the number belongs to the financial year', ValidationError::class, $change($old, $today));
}

// Links for customers
$link = substr(strrchr(BillLink::create(Billing::get($arjunDb, $part)), '/'), 1);
$check('a link opens its bill', $part, BillLink::open($arjunDb, $link));
[$linkId, $linkEnd, $linkSign] = explode('-', $link);
$check('a changed or old link does not', array_fill(0, 2, MedCare\NotFoundError::class), [
    $error(static fn () => BillLink::open($arjunDb, "$typo-$linkEnd-$linkSign")),
    $error(static fn () => BillLink::open($arjunDb, "$linkId-" . ($linkEnd + 1) . "-$linkSign"))]);

// Every report as PDF, and the order of the list
$check('every report is in the list once', array_keys(Reports::all()),
    array_values(array_intersect(array_keys(Reports::all()), array_merge(...array_values(Reports::GROUPS)))));
$check('and the list has no other names', [], array_diff(array_merge(...array_values(Reports::GROUPS)), array_keys(Reports::all())));
foreach (Reports::all() as $key => $report) {
    ReportPdf::write($report, Reports::table($report, ($report['load'])($arjunDb, '2026-01-01', $today)), 'Test', "$folder/report.pdf");
    $check("report $key as PDF", true, str_contains((string) file_get_contents("$folder/report.pdf"), '%%EOF'));
}

unset($palwal, $arjun, $arjunDb, $import);
require __DIR__ . '/attendance.php';
require __DIR__ . '/master_data.php';
require __DIR__ . '/auto_salary.php';
require __DIR__ . '/mobile_punches.php';
require __DIR__ . '/leave_adjustment.php';
require __DIR__ . '/advances.php';
require __DIR__ . '/teams.php';
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
foreach ($files as $file) {
    $file->isDir() ? @rmdir((string) $file) : @unlink((string) $file);
}
@rmdir($folder);
echo $failed ? "$failed of $count checks failed\n" : "All $count checks passed\n";
exit($failed ? 1 : 0);
