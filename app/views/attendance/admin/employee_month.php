<?php
use Attendance\Month;
use Attendance\Services\Corrections;
use Attendance\Services\Shifts;
use Attendance\Branches;
use Attendance\Web;
use MedCare\Clock;
$today = Clock::today();
$address = Web::area() . "/attendance/{$employee['id']}";
$chosen = $day !== '' ? $days[$day] : null;
$time = static fn (?string $value): string => $value ? substr($value, 11) : '';
?>
<div class="page-head">
  <div><h1><?= e($employee['name']) ?></h1><span class="text-secondary"><?= e(implode(' · ', array_filter([$employee['code'], $employee['department'], Branches::label($employee['branch'])]))) ?></span></div>
  <?= view('attendance/month_nav', ['address' => $address, 'month' => $month]) ?>
  <?php if (Web::isAdmin()): ?><a class="btn btn-outline-primary" href="<?= hr_url("/admin/master/{$employee['id']}") ?>">Profile</a><?php endif ?>
</div>
<?= view('attendance/totals', ['total' => $total]) ?>
<?php if ($total['shorts']): ?><p><span class="is-short"><?= $total['shorts'] ?> day(s)</span> with less time than the shift, <?= hours($total['short']) ?> hours altogether.</p><?php endif ?>
<?php if ($total['entered_off'] !== null): ?><p class="text-secondary">The number of days off was entered by hand. The days below have <?= days($total['counted_off']) ?>.<?php if (Web::isAdmin()): ?> It can be changed in the <a href="<?= hr_url("/admin/salary/$month") ?>">salary table</a>.<?php endif ?></p><?php endif ?>
<?php if ($total['entered_holidays'] !== null): ?><p class="text-secondary">The number of holidays was entered by hand. The days below have <?= days($total['counted_holidays']) ?>.<?php if (Web::isAdmin()): ?> It can be changed in the <a href="<?= hr_url("/admin/salary/$month") ?>">salary table</a>.<?php endif ?></p><?php endif ?>
<?php if ($total['auto_leave']): ?><p class="text-secondary"><?= days($total['auto_leave']) ?> absent day(s) of the list below are paid from the leave that was left.<?php if (Web::isAdmin()): ?> It can be changed on the page <a href="<?= hr_url("/admin/leave/$month") ?>">Leave of the month</a>.<?php endif ?></p><?php endif ?>
<?php if ($isFinal): ?><div class="alert alert-info py-2">The salary of this month is final, so the attendance cannot be changed.</div>
<?php elseif ($chosen): ?>
<form method="post" action="<?= hr_url("$address/correct") ?>" class="panel" id="correct">
  <?= csrf() ?><input type="hidden" name="day" value="<?= e($day) ?>">
  <h2>Change <?= show_date($day) ?></h2>
  <div class="row g-3">
    <?= choice('status', 'What counts', Corrections::STATUSES, $chosen['correction']['status'] ?? 'TIMES', 'col-md-4') ?>
    <?= field('in_time', 'In time', $time($chosen['in']), ['type' => 'time', 'width' => 'col-6 col-md-2', 'data-only' => 'TIMES']) ?>
    <?= field('out_time', 'Out time', $time($chosen['out']), ['type' => 'time', 'width' => 'col-6 col-md-2', 'data-only' => 'TIMES']) ?>
    <?= field('reason', 'Reason', '', ['required' => true, 'maxlength' => 300, 'width' => 'col-md-4']) ?>
    <div class="col-12"><button class="btn btn-primary">Save</button>
      <a class="btn btn-outline-secondary" href="<?= e(hr_url($address, ['month' => $month])) ?>">Cancel</a></div>
  </div>
</form>
<?php endif ?>
<?php if (Web::isAdmin() && !$isFinal && $month <= Month::current()): ?>
<div class="panel d-flex flex-wrap align-items-center gap-2">
  <div class="flex-grow-1"><strong>Work from home for the whole month</strong>
    <div class="form-text mt-0">Fills absent, half and missing-punch days until today. Days off, holidays, leave, full days at work and earlier changes stay.</div></div>
  <form method="post" action="<?= hr_url("/admin/attendance/{$employee['id']}/home") ?>" data-confirm="<?= e("Set {$employee['name']} to work from home for " . Month::name($month) . '?') ?>"><?= csrf() ?>
    <input type="hidden" name="month" value="<?= e($month) ?>"><button class="btn btn-primary">Set whole month to WFH</button></form>
  <?php if (in_array('WFH', array_column($days, 'status'), true)): ?>
  <form method="post" action="<?= hr_url("/admin/attendance/{$employee['id']}/home") ?>" data-confirm="Remove work from home from all days of this month?"><?= csrf() ?>
    <input type="hidden" name="month" value="<?= e($month) ?>"><input type="hidden" name="remove" value="1"><button class="btn btn-outline-danger">Remove WFH</button></form>
  <?php endif ?>
</div>
<?php endif ?>
<div class="panel"><div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th>Day</th><th>In</th><th>Out</th><th class="num">Hours</th><th class="num">Extra</th><th>Shift</th><th>Status</th><th>All punches</th><th></th></tr></thead>
  <?php foreach ($days as $date => $result): if ($date > $today && $result['status'] === '') { continue; } ?>
  <tr<?= $date === $day ? ' class="table-active"' : '' ?>>
    <td class="text-nowrap"><?= e((new DateTimeImmutable($date))->format('d M, D')) ?></td>
    <td><?= e($time($result['in']) ?: '–') ?></td><td><?= e($time($result['out']) ?: '–') ?></td>
    <td class="num"><span<?= $result['short'] ? ' class="is-short"' : '' ?>><?= hours($result['minutes']) ?></span></td><td class="num"><?= hours($result['extra']) ?></td>
    <td class="text-nowrap"><?= e(Shifts::label($result['shift'])) ?></td>
    <td><?= view('attendance/day_status', ['result' => $result]) ?></td>
    <td class="small text-secondary"><?= e(implode(' ', $punches[$date] ?? [])) ?></td>
    <td class="text-end"><?php if (!$isFinal && $date <= $today): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(hr_url($address, ['month' => $month, 'day' => $date])) ?>#correct">Change</a><?php endif ?></td>
  </tr>
  <?php endforeach ?>
</table></div></div>
