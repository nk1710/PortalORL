<?php
declare(strict_types=1);

namespace Attendance\Routes;

use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Teams;
use Attendance\Web;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Validation;
use MedCare\ValidationError;
use Portal\Request;
use Portal\Response;

/** The start page of a supervisor, and the list in which an admin chooses the supervisors. */
final class TeamPages
{
    public static function home(Db $db): Response
    {
        $today = Clock::today();
        $team = array_flip(Web::team() ?? []);
        $days = Days::between($db, $today, $today);
        $members = array_values(array_filter($db->all(...Employees::search('', '', 0, 'active')),
            static fn (array $employee): bool => isset($team[$employee['id']])));
        return Web::page('team/home', 'My team', ['today' => $today, 'members' => $members, 'waiting' => Web::waiting(),
            'results' => array_map(static fn (array $employee): ?array => $days[$employee['id']][$today] ?? null,
                array_column($members, null, 'id'))]);
    }

    public static function supervisors(Db $db): Response
    {
        if (Request::method() === 'POST') {
            return Web::run(static function () use ($db): string {
                $sent = is_array($_POST['supervisor'] ?? null) ? $_POST['supervisor'] : [];
                $supervisors = [];
                foreach ($sent as $id => $value) {
                    if (!is_int($id) || !is_string($value) || !preg_match('/^[0-9]{0,15}$/D', $value)) {
                        throw new ValidationError('Please choose the supervisors from the lists.');
                    }
                    $supervisors[$id] = (int) $value ?: null;
                }
                $count = Teams::save($db, Web::actor(), $supervisors);
                return $count ? "The supervisor of $count employee(s) was changed." : 'Nothing was changed.';
            }, '', '/admin/supervisors');
        }
        return Web::page('admin/supervisors', 'Supervisors', ['employees' => self::choices($db)]);
    }

    /** Working employees, and those who have left but are still a supervisor of somebody. */
    public static function choices(Db $db): array
    {
        $used = array_flip(array_column($db->all('SELECT DISTINCT supervisor_id AS id FROM employees WHERE supervisor_id IS NOT NULL '
            . 'AND (left_on IS NULL OR left_on >= ?)', [Clock::today()]), 'id'));
        return array_values(array_filter(array_map(static fn (array $row): array
            => $row + ['has_left' => $row['left_on'] !== null && $row['left_on'] < Clock::today()],
            $db->all(...Employees::search('', '', 0, 'all'))),
            static fn (array $row): bool => !$row['has_left'] || isset($used[$row['id']])));
    }
}
