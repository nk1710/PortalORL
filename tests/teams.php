<?php
/** Supervisors, offices, selfies and the first login. Loaded by run.php; it needs nothing from the other files. */
declare(strict_types=1);

use Attendance\App;
use Attendance\Services\Accounts;
use Attendance\Services\Corrections;
use Attendance\Services\Employees;
use Attendance\Services\Leaves;
use Attendance\Services\MobilePunches;
use Attendance\Services\Offices;
use Attendance\Services\Selfies;
use Attendance\Services\Shifts;
use Attendance\Services\Teams;
use Attendance\Store as AttendanceStore;
use Attendance\Web;
use MedCare\Actor;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\ValidationError;
use Portal\Paths;

(static function () use ($check, $error, $folder): void {
    $db = AttendanceStore::open();
    $hr = new Actor(1, 'hrteam');
    $today = Clock::today();
    if (!Accounts::isSetupDone($db)) {
        $db->insert('admins', ['username' => 'hrteam', 'password_hash' => 'x', 'created_at' => Clock::timestamp()]);
    }
    $department = array_flip(Shifts::departments($db))['HR'];
    $create = static fn (string $code, string $name, array $more = []): int => Employees::create($db, $hr, $more + ['code' => $code,
        'name' => $name, 'department_id' => $department, 'joined_on' => '2025-01-10', 'week_off' => 0], 3_000_000, null);
    [$head, $lead, $one, $two, $alone] = [$create('Q1', 'Hema Head'), $create('Q2', 'Lalit Lead', ['phone' => '9700000002']),
        $create('Q3', 'Omkar One'), $create('Q4', 'Tara Two', ['phone' => '9700000004']), $create('Q5', 'Alka Alone', ['phone' => '9700000005'])];
    $row = static fn (int $id): array => Employees::get($db, $id);

    // Teams
    $check('supervisors are saved together', [3, 0], [Teams::save($db, $hr, [$lead => $head, $one => $lead, $two => $lead, $alone => null]),
        Teams::save($db, $hr, [$lead => $head, $one => $lead])]);
    $check('a team has everybody below, but not the supervisor', [[$lead, $one, $two], [$one, $two], [], []],
        [Teams::members($db, $head), Teams::members($db, $lead), Teams::members($db, $one), Teams::members($db, $alone)]);
    $check('nobody is the own supervisor, also not through others', array_fill(0, 3, ValidationError::class), [
        $error(static fn () => Teams::save($db, $hr, [$one => $one])), $error(static fn () => Teams::save($db, $hr, [$lead => $two])),
        $error(static fn () => Teams::save($db, $hr, [$head => $one]))]);
    $check('an unknown supervisor', ValidationError::class, $error(static fn () => Teams::save($db, $hr, [$one => 999999])));
    $check('after a mistake the old ones stay', [$lead, null], [$row($one)['supervisor_id'], $row($head)['supervisor_id']]);
    $check('two people can change places', [2, [$head, $one, $two]], [Teams::save($db, $hr, [$lead => null, $head => $lead]), Teams::members($db, $lead)]);
    Teams::save($db, $hr, [$lead => $head, $head => null]);
    $check('who decides', ['Lalit Lead', 'the admin'], [Teams::decider($db, $row($one)), Teams::decider($db, $row($alone))]);
    $without = Teams::without($db);
    Employees::update($db, $hr, $two, ['left_on' => Clock::addDays($today, -1)]);
    $check('somebody who has left is in no team', [$one], Teams::members($db, $lead));
    Employees::update($db, $hr, $two, ['left_on' => $today]);
    $check('but still on the last day', [$one, $two], Teams::members($db, $lead));
    Employees::update($db, $hr, $two, ['left_on' => null]);
    Employees::update($db, $hr, $lead, ['left_on' => Clock::addDays($today, -1)]);
    $check('when a supervisor has left, the admin and the one above decide', ['the admin', [$one, $two], $without + 2],
        [Teams::decider($db, $row($one)), Teams::members($db, $head), Teams::without($db)]);
    Employees::update($db, $hr, $lead, ['left_on' => null]);

    // First login
    foreach ([$head, $lead, $one, $two, $alone] as $id) {
        Accounts::resetEmployee($db, $hr, $row($id));
    }
    $login = static fn (string $name, string $password): ?int => Accounts::checkEmployee($db, $name, $password);
    $check('the first password works with capital letters', [$one, $one, $two], [$login('omkar', 'omkar'), $login('Omkar', ' Omkar'),
        $login('9700000004', 'TARA')]);
    $me = static fn (int $id): Actor => new Actor($id, "id$id");
    $complete = static fn (string $phone, string $password): string => $error(static fn ()
        => Accounts::complete($db, $me($one), $row($one), $phone, $password, $password));
    $check('mistakes at the first login', array_fill(0, 5, ValidationError::class), [$complete('9700000004', 'a-good-secret'),
        $complete('9700000003', 'short'), $complete('9700000003', 'Omkar One'), $complete('9700000003', '9700000003'), $complete('9700000003', '')]);
    $check('nothing is saved after a mistake', ['', 1], [$row($one)['phone'], $row($one)['must_change_password']]);
    $check('mobile number and password are saved together', ['none', '9700000003', 0],
        [$complete('9700000003', 'a-good-secret'), $row($one)['phone'], $row($one)['must_change_password']]);
    $check('then the number and the own password work', [$one, null, null], [$login('9700000003', 'a-good-secret'),
        $login('9700000003', 'omkar'), $login('9700000003', 'A-Good-Secret')]);
    $check('the number cannot be changed this way', ValidationError::class, $complete('9700000009', 'another-secret'));
    $check('the own password needs the old one, the first name does not', [ValidationError::class, 'none'], [
        $error(static fn () => Accounts::changeOwn($db, $me($one), $row($one), 'wrong', 'another-secret', 'another-secret')),
        $error(static fn () => Accounts::changeOwn($db, $me($lead), $row($lead), '', 'lead-own-secret', 'lead-own-secret'))]);
    Employees::update($db, $hr, $alone, ['left_on' => Clock::addDays($today, -1)]);
    $check('no login after the last working day', null, $login('9700000005', 'alka'));
    Employees::update($db, $hr, $alone, ['left_on' => $today]);
    $check('but on that day', $alone, $login('9700000005', 'alka'));
    Employees::update($db, $hr, $alone, ['left_on' => null]);

    // Offices
    $near = static fn (float $latitude, float $longitude): array => array_intersect_key(Offices::nearest($db, $latitude, $longitude),
        ['name' => 1, 'distance' => 1]);
    $check('there are four offices', 4, count(Offices::all($db)));
    foreach ([['CR Park', 28.5403448, 77.2470572], ['Arjun Nagar', 28.5600421, 77.1999758], ['Palwal', 28.1392497, 77.3236766]] as [$name, $latitude, $longitude]) {
        $office = $near($latitude, $longitude);
        $check("at $name", [true, 0], [str_contains($office['name'], $name), $office['distance']]);
    }
    $check('marking at a clinic counts at once', ['OFFICE', 'APPROVED', true], (static function () use ($db, $me, $two): array {
        $punch = MobilePunches::mark($db, $me($two), $two, 'IN', 28.5600421, 77.1999758, 15.0, 'x.jpg');
        return [$punch['place'], $punch['status'], str_contains($punch['office'], 'Arjun Nagar')];
    })());
    Offices::save($db, $hr, null, 'New clinic', 28.6, 77.1, 50);
    $new = (int) $db->value("SELECT id FROM offices WHERE name = 'New clinic'");
    $check('a name exists once', ValidationError::class, $error(static fn () => Offices::save($db, $hr, null, 'new CLINIC', 28.6, 77.1, 50)));
    Offices::delete($db, $hr, $new);
    $check('a removed place', [4, NotFoundError::class], [count(Offices::all($db)), $error(static fn () => Offices::delete($db, $hr, $new))]);

    // An update keeps the place that an admin has entered in the settings.
    $files = glob(dirname(__DIR__) . '/app/Attendance/migrations/*.sql');
    mkdir("$folder/before-offices");
    foreach (array_slice($files, 0, 10) as $file) {
        copy($file, "$folder/before-offices/" . basename($file));
    }
    $old = new Db("$folder/before-offices.db", "$folder/before-offices");
    $old->migrate();
    $old->run("INSERT INTO settings (key, value) VALUES ('office_name', 'Main house'), ('office_latitude', '28.5'), ('office_radius', '150')");
    $old = new Db("$folder/before-offices.db", dirname($files[0]));
    $old->migrate();
    $check('the office of the settings is kept', [['id' => 1, 'name' => 'Main house', 'latitude' => 28.5, 'longitude' => 77.295892, 'radius' => 150], 4, 0],
        [Offices::all($old)[0], count(Offices::all($old)), $old->value("SELECT COUNT(*) FROM settings WHERE key LIKE 'office%'")]);
    unset($old);

    // Selfies
    Selfies::deleteOld($db); // of the other files
    $photo = static function (string $name, string $at) use ($db, $two): int {
        file_put_contents(Paths::folder('attendance/selfies') . "/$name", 'photo');
        return $db->insert('mobile_punches', ['employee_id' => $two, 'at' => $at, 'kind' => 'IN', 'place' => 'OFFICE', 'latitude' => 28.5,
            'longitude' => 77.2, 'accuracy' => 10, 'distance' => 5, 'status' => 'APPROVED', 'selfie' => $name]);
    };
    $kept = $photo('kept.jpg', Clock::addDays($today, -Selfies::KEEP_DAYS) . ' 09:00');
    $gone = $photo('gone.jpg', Clock::addDays($today, -Selfies::KEEP_DAYS - 1) . ' 09:00');
    $check('old selfies are deleted once', [1, 0], [Selfies::deleteOld($db), Selfies::deleteOld($db)]);
    $check('newer ones and the punches stay', [true, false, NotFoundError::class], [is_file(Selfies::file(MobilePunches::get($db, $kept))),
        is_file(Paths::folder('attendance/selfies') . '/gone.jpg'), $error(static fn () => Selfies::file(MobilePunches::get($db, $gone)))]);

    // What a supervisor can open. The pages are called like by the web server.
    $request = static function (int $id, string $path, ?array $form = null) use ($db): array {
        $user = Employees::get($db, $id);
        $_SESSION = ['kind' => Web::EMPLOYEE, 'user_id' => $id, 'credential' => hash('sha256', (string) $user['password_hash']),
            'csrf_token' => 'token', 'seen' => time()];
        $_SERVER['REQUEST_METHOD'] = $form === null ? 'GET' : 'POST';
        $_POST = ($form ?? []) + ['csrf_token' => 'token'];
        Web::loadUser($db);
        $dispatch = new ReflectionMethod(App::class, 'dispatch');
        (new ReflectionProperty(App::class, 'currentPath'))->setValue(null, $path);
        try {
            $response = $dispatch->invoke(null, $db, $path);
            return [$response->status, $response->headers['Location'] ?? '', $response->body];
        } catch (MedCare\HttpError $problem) {
            return [$problem->status, '', ''];
        } catch (NotFoundError) {
            return [404, '', ''];
        }
    };
    $day = Clock::addDays($today, -1);
    $ask = static fn (int $id): int => Leaves::request($db, $me($id), $id, ['kind' => 'UNPAID', 'from_day' => $d = Clock::addDays($today, 10 + (date('w', strtotime(Clock::addDays($today, 10))) === '0' ? 1 : 0)),
        'to_day' => $d, 'half_day' => false, 'reason' => 'Family']);
    [$ofOne, $ofLead, $ofAlone] = [$ask($one), $ask($lead), $ask($alone)];
    Corrections::request($db, $me($one), $one, $day, '09:00', '17:00', 'Forgot');
    Corrections::request($db, $me($alone), $alone, $day, '09:00', '17:00', 'Forgot');
    $status = static fn (string $table, int $id): string => $db->value("SELECT status FROM $table WHERE id = ?", [$id]);
    $regularization = static fn (int $id): int => (int) $db->value('SELECT MAX(id) FROM regularizations WHERE employee_id = ?', [$id]);
    $punch = MobilePunches::mark($db, $me($one), $one, 'IN', 28.7, 77.1, 15.0, 'kept.jpg');
    $foreign = MobilePunches::mark($db, $me($alone), $alone, 'IN', 28.7, 77.1, 15.0, 'kept.jpg');

    foreach (['/team', '/team/attendance', "/team/attendance/$one", '/team/punches', '/team/requests', "/team/selfies/{$punch['id']}"] as $path) {
        $check("a supervisor opens $path", 200, $request($lead, $path)[0]);
        $check("an employee without a team does not open $path", 403, $request($one, $path)[0]);
    }
    $check('a supervisor sees only the team', [true, true, true, false, false, false], [...array_map(static fn (string $path): bool
        => str_contains($request($lead, $path)[2], 'Omkar One'), ['/team', '/team/attendance', '/team/requests']), ...array_map(static fn (string $path): bool
        => str_contains($request($lead, $path)[2], 'Alka Alone'), ['/team', '/team/attendance', '/team/requests'])]);
    $check('no salary on the pages of a supervisor', [], array_filter(['/team', '/team/attendance', "/team/attendance/$one", '/team/punches', '/team/requests'],
        static fn (string $path): bool => preg_match('~/attendance/admin|30,000|salary table~', $request($lead, $path)[2]) === 1));
    $check('the pages of the admins stay closed', [403, 403, 403], [$request($lead, '/admin')[0], $request($lead, "/admin/employees/$one")[0],
        $request($lead, '/admin/salary')[0]]);
    $check('people outside the team, and the supervisor, cannot be opened', [404, 404, 404], [$request($lead, "/team/attendance/$alone")[0],
        $request($lead, "/team/attendance/$lead")[0], $request($lead, "/team/selfies/{$foreign['id']}")[0]]);
    $check('nobody decides about strangers or about oneself', [404, 404, 404, 404, 'PENDING', 'PENDING', 'PENDING'], [
        $request($lead, "/team/requests/leave/$ofAlone", ['decision' => 'approve'])[0], $request($lead, "/team/requests/leave/$ofLead", ['decision' => 'approve'])[0],
        $request($lead, '/team/requests/regularization/' . $regularization($alone), ['decision' => 'approve'])[0],
        $request($lead, "/team/attendance/$alone/correct", ['day' => $day, 'status' => 'P', 'reason' => 'x'])[0],
        $status('leave_requests', $ofAlone), $status('leave_requests', $ofLead), $status('regularizations', $regularization($alone))]);
    $request($lead, '/team/punches/decide', ['decision' => 'approve', 'ids' => [(string) $punch['id'], (string) $foreign['id']]]);
    $check('one stranger in the list stops all punches', ['PENDING', 'PENDING'], [$status('mobile_punches', $punch['id']), $status('mobile_punches', $foreign['id'])]);
    $request($lead, '/team/requests/new', ['employee_id' => (string) $alone, 'kind' => 'UNPAID', 'from_day' => Clock::addDays($today, 20), 'reason' => 'x']);
    $check('no leave for a stranger', 1, count(Leaves::all($db, $alone, null)));
    $request($lead, "/team/requests/leave/$ofOne", ['decision' => 'approve']);
    $request($lead, '/team/requests/regularization/' . $regularization($one), ['decision' => 'approve']);
    $request($lead, '/team/punches/decide', ['decision' => 'reject', 'ids' => [(string) $punch['id']]]);
    $check('a supervisor decides about the team', ['APPROVED', 'APPROVED', 'REJECTED', 'Lalit Lead (Q2)'], [$status('leave_requests', $ofOne),
        $status('regularizations', $regularization($one)), $status('mobile_punches', $punch['id']),
        $db->value('SELECT decided_by FROM leave_requests WHERE id = ?', [$ofOne])]);
    $check('a correction by the supervisor', [303, 'A'], [$request($lead, "/team/attendance/$one/correct", ['day' => $day, 'status' => 'A', 'reason' => 'Was not there'])[0],
        $db->value('SELECT status FROM corrections WHERE employee_id = ? AND day = ?', [$one, $day])]);

    // What the first name as password allows
    $check('without a mobile number only the first step opens', [[303, '/attendance/my/start'], 200], [array_slice($request($head, '/my'), 0, 2), $request($head, '/my/start')[0]]);
    Employees::update($db, $hr, $head, ['phone' => '9700000001']);
    $check('a supervisor needs an own password', [[303, '/attendance/my/password'], 200], [array_slice($request($head, '/team'), 0, 2), $request($head, '/my/password')[0]]);
    $check('others can wait, but see no payslips', [200, 303, 303, 200], [$request($two, '/my')[0], $request($two, '/my/payslips')[0],
        $request($two, '/my/payslips/1')[0], $request($one, '/my/payslips')[0]]);
    Employees::update($db, $hr, $two, ['bank_account' => '5550001112']);
    Employees::update($db, $hr, $one, ['bank_account' => '5550002223']);
    $check('and no bank account', [false, true], [str_contains($request($two, '/my/profile')[2], '5550001112'), str_contains($request($one, '/my/profile')[2], '5550002223')]);
    $_SESSION = $_POST = [];
    Web::loadUser($db);
})();
