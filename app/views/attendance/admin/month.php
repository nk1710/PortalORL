<?php
use Attendance\Services\Days;
use Attendance\Services\Shifts;
use Attendance\Web;
$area = Web::area();
$query = ['branch' => $branch, 'department' => $department ?: ''];
?>
<div class="page-head"><h1><?= Web::isAdmin() ? 'Attendance' : 'Attendance of my team' ?></h1>
  <?= view('attendance/month_nav', ['address' => "$area/attendance", 'month' => $month, 'query' => $query]) ?>
  <?php if (Web::isAdmin()): ?><a class="btn btn-outline-primary no-print" href="<?= e(hr_url('/admin/attendance/export', ['month' => $month] + $query)) ?>">Excel</a><?php endif ?></div>
<?php if (Web::isAdmin()): ?><?= view('attendance/admin/filters', ['branch' => $branch, 'department' => $department, 'departments' => $departments, 'hidden' => ['month' => $month]]) ?><?php endif ?>
<div class="panel">
  <?php if (!$employees): ?><p class="empty">No employees in this month.</p><?php else: ?>
  <div class="table-responsive"><table class="table table-sm month-table mb-0">
    <thead><tr><th class="sticky-name">Employee</th><th class="num">Paid</th><th class="num">Absent</th><th class="num">Leave</th><th class="num">Late</th><th class="num" title="Days with less time than the shift">Short</th>
      <?php foreach (array_keys(reset($days)) as $day): $date = new DateTimeImmutable($day); ?><th class="<?= $date->format('w') === '0' ? 'is-sunday' : '' ?>"><?= $date->format('j') ?><br><?= substr($date->format('D'), 0, 2) ?></th><?php endforeach ?></tr></thead>
    <?php foreach ($employees as $employee): $total = $totals[$employee['id']]; ?>
    <tr><td class="sticky-name"><a href="<?= e(hr_url("$area/attendance/{$employee['id']}", ['month' => $month])) ?>"><?= e($employee['name']) ?></a><div class="small text-secondary"><?= e($employee['code'] . ' · ' . $employee['department']) ?></div></td>
      <td class="num"><strong><?= days($total['paid']) ?></strong></td><td class="num"><?= days($total['absent']) ?></td><td class="num"><?= days($total['leave']) ?></td><td class="num"><?= $total['lates'] ?></td><td class="num"><?= $total['shorts'] ? '<span class="is-short">' . $total['shorts'] . '</span>' : 0 ?></td>
      <?php foreach ($days[$employee['id']] as $day => $result):
          $time = static fn (?string $value): string => $value ? substr($value, 11) : '?';
          $hint = implode(', ', array_filter([Days::LABELS[$result['status']] ?? '', $result['in'] ? $time($result['in']) . '–' . $time($result['out']) : '',
              Shifts::label($result['shift']), $result['late'] ? 'late by ' . hours($result['late']) : '', $result['short'] ? hours($result['short']) . ' less than the shift' : '', $result['holiday']])); ?>
      <td title="<?= e($hint) ?>"><?php if ($result['status'] !== ''): ?><span class="day-code day-<?= strtolower($result['status']) ?><?= $result['late'] ? ' is-late' : '' ?><?= $result['short'] ? ' is-short' : '' ?>"><?= e($result['status']) ?></span><?php endif ?></td>
      <?php endforeach ?>
    </tr>
    <?php endforeach ?>
  </table></div>
  <div class="day-legend"><?php foreach (Days::LABELS as $status => $label): ?><span><span class="day-code day-<?= strtolower($status) ?>"><?= e($status) ?></span> <?= e($label) ?></span><?php endforeach ?><span><span class="day-code day-p is-late">P</span> Late</span><span><span class="day-code day-p is-short">P</span> Less time than the shift</span></div>
  <p class="form-text mb-0"><?= $countsPunches ? 'Every day with a punch counts as a full day, also when a punch is missing.' : 'A day with a missing punch counts as absent until it is corrected.' ?><?php if (Web::isAdmin()): ?> This can be changed in the <a href="<?= hr_url('/admin/settings') ?>">settings</a>.<?php endif ?></p>
  <?php endif ?>
</div>
