<?php
/** Attendance on the phone, and the login with a name or a mobile number. Loaded by run.php after auto_salary.php. */
declare(strict_types=1);

use Attendance\Month;
use Attendance\Services\Accounts;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\MobilePunches;
use Attendance\Services\Offices;
use Attendance\Services\Payroll;
use Attendance\Services\Punches;
use Attendance\Services\Shifts;
use Attendance\Store as AttendanceStore;
use MedCare\Actor;
use MedCare\Clock;
use MedCare\NotFoundError;
use MedCare\Spreadsheet\Sheet;
use MedCare\ValidationError;

(static function () use ($check, $error): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');
    $create = static fn (string $code, string $name, string $phone = '', array $more = []): int => Employees::create($db, $hr,
        $more + ['code' => $code, 'name' => $name, 'phone' => $phone, 'department_id' => array_flip(Shifts::departments($db))['HR'],
            'joined_on' => '2025-01-10'], 3_000_000, null);
    $login = static fn (string $name, string $password): ?int => Accounts::checkEmployee($db, $name, $password);

    // Login
    [$rahul, $other, $asha] = [$create('M1', 'Mr. Rahul Verma', '9811111111'), $create('M2', 'Rahul Gupta', '9822222222'), $create('M3', 'Asha Rani')];
    $check('nobody logs in before the login is made', null, $login('Asha Rani', 'asha'));
    foreach ([$rahul, $other, $asha] as $id) {
        Accounts::resetEmployee($db, $hr, Employees::get($db, $id));
    }
    $check('login with name, first name, mobile number and ID', array_fill(0, 6, $rahul), [$login('Rahul Verma', 'rahul'),
        $login(' mr rahul  verma ', 'rahul'), $login('9811111111', 'rahul'), $login('+91 98111 11111', 'rahul'), $login('m1', 'rahul'),
        $login('RAHUL VERMA', 'rahul')]);
    $check('a first name that two people have logs nobody in', [null, $asha], [$login('rahul', 'rahul'), $login('asha', 'asha')]);
    $check('a wrong password, an unknown name and an empty name', [null, null, null],
        [$login('Asha Rani', 'rahul'), $login('Nobody', 'nobody'), $login('', 'asha')]);
    Accounts::changeOwn($db, new Actor($other, 'M2'), Employees::get($db, $other), 'rahul', 'my-own-secret', 'my-own-secret');
    $check('own passwords tell them apart', [$rahul, $other], [$login('rahul', 'rahul'), $login('rahul', 'my-own-secret')]);
    Employees::update($db, $hr, $asha, ['login_active' => 0]);
    $check('a blocked login', null, $login('asha', 'asha'));

    // Place
    [$latitude, $longitude] = [28.5407197, 77.295892];
    $check('distances', [0, 100, 9768], [Offices::distance($latitude, $longitude, $latitude, $longitude),
        Offices::distance($latitude, $longitude, $latitude + 0.0008993, $longitude),
        Offices::distance($latitude, $longitude, $latitude, $longitude + 0.1)]);
    $mark = static fn (int $id, float $north = 0.0, float $accuracy = 20.0, string $kind = 'IN'): array
        => MobilePunches::mark($db, new Actor($id, "id$id"), $id, $kind, $latitude + $north, $longitude, $accuracy, 'selfie.jpg');
    $counted = static fn (int $id): int => (int) $db->value('SELECT COUNT(*) FROM punches WHERE employee_id = ?', [$id]);
    $today = Clock::today();
    $punch = $mark($rahul, 0.0008);
    $check('89 m away is the office and counts at once', ['OFFICE', 'APPROVED', 89, 1],
        [$punch['place'], $punch['status'], $punch['distance'], $counted($rahul)]);
    $check('the day is no absence any more', substr($punch['at'], 11),
        substr(Days::between($db, $today, $today, $rahul)[$rahul][$today]['in'], 11));
    $check('a second click within minutes is refused', [ValidationError::class, 1], [$error(static fn () => $mark($rahul)), $counted($rahul)]);
    $remote = $mark($other, 0.001);
    $check('111 m away is remote and waits', ['REMOTE', 'PENDING', 0, 1],
        [$remote['place'], $remote['status'], $counted($other), count(MobilePunches::all($db, ['status' => 'PENDING']))]);
    $check('without a selfie nothing is saved', ValidationError::class, $error(static fn ()
        => MobilePunches::mark($db, new Actor($asha, 'M3'), $asha, 'IN', $latitude, $longitude, 10.0, '')));
    $check('a rough location is not the office', 'REMOTE', $mark($asha, 0.0, 900.0)['place']);
    foreach (['latitude' => [$asha, 100.0], 'accuracy' => [$asha, 0.0, NAN], 'kind' => [$asha, 0.0, 5.0, 'X']] as $name => $values) {
        $check("a wrong $name is refused", ValidationError::class, $error(static fn () => $mark(...$values)));
    }
    $later = $create('M4', 'Not Started', more: ['joined_on' => Clock::addDays($today, 3)]);
    $check('nobody marks attendance before joining', ValidationError::class, $error(static fn () => $mark($later)));

    // Decisions
    $month = Month::current();
    Payroll::calculate($db, $hr, $month);
    $hasSlip = static fn (int $id): bool => in_array($id, array_column(Payroll::slips($db, $month), 'employee_id'), true);
    $check('a waiting punch makes no salary, but a warning', [true, false, 1], [$hasSlip($rahul), $hasSlip($other),
        count(array_filter(Payroll::warnings($db, $month), static fn (string $text): bool => str_contains($text, 'remote punch')))]);
    $check('approving makes the salary out of date', [1, 1, true, 0], [MobilePunches::decide($db, $hr, [$remote['id']], true, ''),
        $counted($other), Payroll::isOutdated($db, $month), MobilePunches::decide($db, $hr, [$remote['id']], true, '')]);
    Payroll::calculate($db, $hr, $month);
    $check('and the approved punch counts', true, $hasSlip($other));
    MobilePunches::decide($db, $hr, [$remote['id'], $punch['id']], false, 'Not there');
    $check('rejected punches do not count', [0, 0], [$counted($rahul), $counted($other)]);
    $check('after a rejected punch it can be marked again', 'OFFICE', $mark($rahul)['place']);
    $check('an unknown punch', NotFoundError::class, $error(static fn () => MobilePunches::decide($db, $hr, [99999], true, '')));

    // A punch of the machine in the same minute stays when the one of the phone is rejected.
    $file = (int) $db->value('SELECT MIN(id) FROM punch_imports WHERE is_mobile = 0');
    $db->insert('punches', ['employee_id' => $other, 'at' => $remote['at'], 'import_id' => $file]);
    MobilePunches::decide($db, $hr, [$remote['id']], true, '');
    MobilePunches::decide($db, $hr, [$remote['id']], false, '');
    $check('the machine keeps its own punch', 1, $counted($other));
    $own = (int) $db->value('SELECT id FROM punch_imports WHERE is_mobile = 1');
    $db->run('DELETE FROM punches WHERE import_id = ? AND at >= ?', [$file, $today]);
    $check('punches of the phone are not the last ones of the machine', null, Punches::lastOfMachine($db, $today, Clock::addDays($today, 1)));
    $check('punches of the phone cannot be undone like a file', [NotFoundError::class, false],
        [$error(static fn () => Punches::undo($db, $hr, $own)), in_array($own, array_column(Punches::imports($db), 'id'), true)]);

    // A final month
    $db->run("INSERT INTO pay_months (month, status, calculated_at) VALUES ('2025-02', 'FINAL', '2025-03-01 10:00:00')");
    $old = $db->insert('mobile_punches', ['at' => '2025-02-03 09:00', 'employee_id' => $rahul, 'status' => 'PENDING'] + array_diff_key($remote, ['id' => 1]));
    $check('a final month is closed for decisions', ValidationError::class, $error(static fn () => MobilePunches::decide($db, $hr, [$old], true, '')));

    $check('filters of the list', [1, 3, 1], [count(MobilePunches::all($db, ['from' => '2025-02-01', 'to' => '2025-02-03'])),
        count(MobilePunches::all($db, ['employee' => $rahul])), count(MobilePunches::all($db, ['place' => 'REMOTE', 'from' => $today, 'status' => 'PENDING']))]);
    $check('the Excel list', 5, count(Sheet::read(Files::mobilePunches(MobilePunches::all($db, [])), ['employeeid', 'place'])->rows));
    Offices::save($db, $hr, 1, 'Jasola', $latitude, $longitude, 200);
    $check('a larger radius', 'OFFICE', $mark($other, 0.001)['place']);
    $check('distance as text', ['80 m', '3.2 km'], [MobilePunches::distanceLabel(80), MobilePunches::distanceLabel(3210)]);
})();
