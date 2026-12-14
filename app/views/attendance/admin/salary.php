<?php
use Attendance\Month;
$existing = array_column($months, 'month');
$open = array_values(array_diff([Month::add(Month::current(), -1), Month::current()], $existing));
?>
<div class="page-head"><h1>Salary</h1><div class="d-flex gap-2">
  <?php foreach ($open as $month): ?><form method="post" action="<?= hr_url("/admin/salary/$month/calculate") ?>"><?= csrf() ?><button class="btn btn-primary">Calculate <?= e(Month::name($month)) ?></button></form><?php endforeach ?></div></div>
<div class="panel">
  <?php if (!$months): ?><p class="empty">No salary is calculated yet. Import the punches of the month first, then press "Calculate".</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Month</th><th>Status</th><th class="num">Employees</th><th class="num">Net salaries</th><th></th></tr></thead>
    <?php foreach ($months as $row): ?>
    <tr><td><a href="<?= hr_url("/admin/salary/{$row['month']}") ?>"><?= e(Month::name($row['month'])) ?></a></td>
      <td><?= $row['status'] === 'FINAL' ? '<span class="badge text-bg-success">Final</span> <span class="small text-secondary">by ' . e($row['finalized_by']) . '</span>' : '<span class="badge text-bg-warning">Draft</span>' ?></td>
      <td class="num"><?= $row['employees'] ?></td><td class="num"><?= money($row['net']) ?></td>
      <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= hr_url("/admin/salary/{$row['month']}") ?>">Open</a></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
