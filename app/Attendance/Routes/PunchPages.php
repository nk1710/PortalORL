<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Services\Files;
use Attendance\Services\MobilePunches;
use Attendance\Services\Offices;
use Attendance\Services\Selfies;
use Attendance\Services\Teams;
use Attendance\Web;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Upload;
use MedCare\Validation;
use MedCare\ValidationError;
use Portal\Request;
use Portal\Response;

/** Marking the attendance on the phone, and the list of these punches for admins and supervisors. */
final class PunchPages
{
    public static function mark(Db $db): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static function () use ($db): string {
                $place = [];
                foreach (['latitude', 'longitude', 'accuracy'] as $key) {
                    $value = Request::form($key);
                    if (!is_numeric($value)) {
                        throw new ValidationError('Your location is missing. Please allow the location and try again.');
                    }
                    $place[] = (float) $value;
                }
                if (!Upload::isSent('selfie')) {
                    throw new ValidationError('The selfie is missing. Please allow the camera and try again.');
                }
                $selfie = Selfies::store(Upload::receive('selfie', Selfies::MAX_MB));
                try {
                    $punch = MobilePunches::mark($db, Web::actor(), Web::user()['id'], Request::form('kind'), ...[...$place, $selfie]);
                } catch (\Throwable $error) {
                    Selfies::delete($selfie);
                    throw $error;
                }
                $label = MobilePunches::PLACES[$punch['place']] . ' ' . MobilePunches::KINDS[$punch['kind']];
                return "$label saved at " . substr($punch['at'], 11) . '.' . ($punch['place'] === 'OFFICE' ? ''
                    : ' You are ' . MobilePunches::distanceLabel($punch['distance']) . ' from ' . $punch['office'] . '. It counts when '
                        . Teams::decider($db, Web::user()) . ' has approved it.'
                    . ($punch['accuracy'] > MobilePunches::MAX_ACCURACY ? ' Your phone gave only a rough location: please switch on GPS and exact location.' : ''));
            }, '', '/my/mark');
        }
        $today = Clock::today();
        $punches = MobilePunches::all($db, ['employee' => Web::user()['id'], 'from' => Clock::addDays($today, -30), 'to' => $today]);
        $last = array_values(array_filter($punches, static fn (array $punch): bool
            => $punch['status'] !== 'REJECTED' && strtotime($punch['at']) > time() - 16 * 3600))[0] ?? null;
        return Web::page('my/mark', 'Mark attendance', ['punches' => $punches, 'offices' => Offices::all($db),
            'decider' => Teams::decider($db, Web::user()),
            'next' => ($last['kind'] ?? 'OUT') === 'IN' ? 'OUT' : 'IN']);
    }

    /** @return array{from: string, to: string, place: string, status: string} */
    private static function filter(): array
    {
        $day = static function (string $key): string {
            $value = Request::query($key);
            return preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $value)
                && checkdate((int) substr($value, 5, 2), (int) substr($value, 8), (int) substr($value, 0, 4)) ? $value : Clock::today();
        };
        $place = Request::query('place');
        return ['from' => $day('from'), 'to' => $day('to'), 'place' => isset(MobilePunches::PLACES[$place]) ? $place : '',
            'status' => ''];
    }

    public static function index(Db $db): Response
    {
        $filter = self::filter();
        return Web::page('admin/punches', 'Phone attendance', ['filter' => $filter, 'punches' => MobilePunches::all($db, $filter, team: Web::team()),
            'waiting' => MobilePunches::all($db, ['status' => 'PENDING'], team: Web::team()), 'offices' => Offices::all($db)]);
    }

    public static function selfie(Db $db, int $id): Response
    {
        $punch = MobilePunches::get($db, $id);
        Web::requireTeam($punch['employee_id']);
        return Response::inline(Selfies::file($punch), 'image/jpeg');
    }

    public static function export(Db $db): Response
    {
        return AttendancePages::excel(Files::mobilePunches(MobilePunches::all($db, self::filter(), 100_000)), 'phone-attendance');
    }

    public static function decide(Db $db): Response
    {
        $filter = array_filter(self::filter());
        return Web::run(static function () use ($db): string {
            $decision = Request::form('decision');
            $ids = array_map(intval(...), is_array($_POST['ids'] ?? null) ? array_filter($_POST['ids'], is_string(...)) : []);
            if (!in_array($decision, ['approve', 'reject'], true) || !$ids) {
                throw new ValidationError('Please tick the punches first.');
            }
            foreach ($ids as $id) {
                Web::requireTeam(MobilePunches::get($db, $id)['employee_id']);
            }
            $count = MobilePunches::decide($db, Web::actor(), $ids, $decision === 'approve',
                mb_substr(Validation::squash(Request::form('note')), 0, 300));
            return "$count punch(es) " . ($decision === 'approve' ? 'approved. They count for the attendance now.' : 'rejected. They do not count.');
        }, '', Web::area() . '/punches', $filter);
    }
}
