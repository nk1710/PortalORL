<?php
use Attendance\Services\Shifts;
use MedCare\Clock;
$query = ['branch' => $branch, 'department' => $department];
$days = array_map(static fn (int $index): string => Clock::addDays($from, $index), range(0, 6));
$weekDay = static fn (string $day): int => (int) (new DateTimeImmutable($day))->format('w');
?>
<div class="page-head"><h1>Roster</h1>
  <div class="month-nav">
    <a class="btn btn-outline-primary" href="<?= e(hr_url('/admin/roster', ['week' => Clock::addDays($from, -7)] + $query)) ?>" aria-label="Week before">‹</a>
    <strong><?= show_date($from) ?> to <?= show_date($days[6]) ?></strong>
    <a class="btn btn-outline-primary" href="<?= e(hr_url('/admin/roster', ['week' => Clock::addDays($from, 7)] + $query)) ?>" aria-label="Week after">›</a>
  </div></div>
<p class="text-secondary">The roster is optional. Without an entry, the usual shift of the employee counts, or the shift that fits the first punch.</p>
<?= view('attendance/admin/filters', ['branch' => $branch, 'department' => $department, 'departments' => $departments, 'hidden' => ['week' => $from], 'all' => false]) ?>
<?php if (!$employees): ?><div class="panel"><p class="empty">No employees in this department.</p></div><?php else: ?>
<form method="post" action="<?= e(hr_url('/admin/roster', ['week' => $from] + $query)) ?>" class="panel">
  <?= csrf() ?>
  <div class="table-responsive"><table class="table align-middle roster-table">
    <thead><tr><th class="sticky-name">Employee</th><?php foreach ($days as $day): ?><th><?= e((new DateTimeImmutable($day))->format('D, d M')) ?><?php if (isset($holidays[$day])): ?><div class="small text-secondary"><?= e($holidays[$day]) ?></div><?php endif ?></th><?php endforeach ?></tr></thead>
    <?php foreach ($employees as $employee): ?>
    <tr><td class="sticky-name"><?= e($employee['name']) ?><div class="small text-secondary"><?= e($employee['code']) ?></div></td>
      <?php foreach ($days as $day): $value = $plan[$employee['id']][$day] ?? ''; ?>
      <td><select class="form-select form-select-sm" name="plan[<?= $employee['id'] ?>][<?= $day ?>]" aria-label="<?= e("{$employee['name']}, $day") ?>">
        <option value=""><?= $weekDay($day) === $employee['week_off'] ? '(day off)' : '–' ?></option>
        <option value="off"<?= selected($value === 'off') ?>>Day off</option>
        <?php foreach ($shifts as $id => $shift): if ($shift['department_id'] !== $department || (!$shift['active'] && $value !== (string) $id)) { continue; } ?>
        <option value="<?= $id ?>"<?= selected($value === (string) $id) ?>><?= e(Shifts::label($shift)) ?></option><?php endforeach ?></select></td>
      <?php endforeach ?></tr>
    <?php endforeach ?>
  </table></div>
  <button class="btn btn-primary">Save roster</button>
  <button class="btn btn-outline-primary" name="copy" value="1" formnovalidate>Copy the week before</button>
</form>
<?php endif ?>
