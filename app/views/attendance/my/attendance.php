<?php
use Attendance\Services\Shifts;
use MedCare\Clock;
$today = Clock::today();
?>
<div class="page-head"><h1>My attendance</h1><?= view('attendance/month_nav', ['address' => '/my/attendance', 'month' => $month]) ?></div>
<?= view('attendance/totals', ['total' => $total]) ?>
<?php if ($total['shorts']): ?><p><span class="is-short"><?= $total['shorts'] ?> day(s)</span> with less time than the shift, <?= hours($total['short']) ?> hours altogether.</p><?php endif ?>
<?php if ($total['auto_leave']): ?><p class="text-secondary"><?= days($total['auto_leave']) ?> absent day(s) of the list below are paid from your leave.</p><?php endif ?>
<div class="panel"><div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th>Day</th><th>In</th><th>Out</th><th>Status</th><th class="num d-none d-sm-table-cell">Hours</th><th class="d-none d-sm-table-cell">Shift</th></tr></thead>
  <?php foreach ($days as $day => $result): if ($day > $today && $result['status'] === '') { continue; } ?>
  <tr>
    <td class="text-nowrap"><?= e((new DateTimeImmutable($day))->format('d M, D')) ?></td>
    <td><?= $result['in'] ? e(substr($result['in'], 11)) : '–' ?></td>
    <td><?= $result['out'] ? e(substr($result['out'], 11)) : '–' ?></td>
    <td><?= view('attendance/day_status', ['result' => $result]) ?><?php if (!$isFinal && $day <= $today && !in_array($result['status'], ['', 'P', 'L', 'WO', 'H', 'IN'], true)): ?>
      <a class="ms-1 small" href="<?= e(hr_url('/my/regularize', ['day' => $day])) ?>">Regularize</a><?php endif ?></td>
    <td class="num d-none d-sm-table-cell"><span<?= $result['short'] ? ' class="is-short"' : '' ?>><?= hours($result['minutes']) ?></span></td>
    <td class="text-nowrap d-none d-sm-table-cell"><?= e(Shifts::label($result['shift'])) ?></td>
  </tr>
  <?php endforeach ?>
</table></div></div>
