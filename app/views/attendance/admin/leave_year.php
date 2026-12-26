<?php
use Attendance\Month;
use Attendance\Services\LeaveRegister;
$current = Month::current();
$thisYear = (int) substr($current, 0, 4);
$filter = array_filter(['branch' => $branch, 'department' => $department ?: '']);
$link = static fn (int $to): string => e(hr_url('/admin/leave', ['year' => $to] + $filter));
$sum = static fn (string $key): int => array_sum(array_column($rows, $key));
$number = static fn (?int $halves): string => $halves === null ? '–' : ($halves < 0 ? '<span class="text-danger">' . days($halves) . '</span>' : days($halves));
?>
<div class="page-head"><h1>Leave register</h1>
  <div class="month-nav no-print">
    <?php if ($year > LeaveRegister::FIRST_YEAR): ?><a class="btn btn-outline-primary" href="<?= $link($year - 1) ?>" aria-label="Year before">‹</a><?php endif ?>
    <strong><?= $year ?></strong>
    <?php if ($year < $thisYear): ?><a class="btn btn-outline-primary" href="<?= $link($year + 1) ?>" aria-label="Year after">›</a><?php endif ?>
  </div>
  <div class="d-flex gap-2 flex-wrap ms-auto no-print">
    <a class="btn btn-outline-primary" href="#import">Import</a>
    <a class="btn btn-outline-primary" href="<?= e(hr_url('/admin/leave/export', ['year' => $year] + $filter)) ?>">Excel</a>
    <a class="btn btn-primary" href="<?= e(hr_url("/admin/leave/$current", $filter)) ?>">Enter leave of <?= e(Month::name($current)) ?></a></div></div>
<?= view('attendance/admin/filters', ['branch' => $branch, 'department' => $department, 'departments' => $departments, 'hidden' => ['year' => $year]]) ?>
<div class="row g-3 mb-3">
  <div class="col-4"><div class="tile"><div class="label">Leave altogether</div><div class="value"><?= days($sum('total')) ?></div></div></div>
  <div class="col-4"><div class="tile"><div class="label">Taken in <?= $year ?></div><div class="value"><?= days($sum('taken')) ?></div></div></div>
  <div class="col-4"><div class="tile"><div class="label"><?= $year === $thisYear ? 'Left now' : "Left at the end of $year" ?></div><div class="value"><?= days($sum('left')) ?></div></div></div>
</div>
<div class="panel">
  <p class="text-secondary">Days of paid leave. Click a month to add or change its leave. <strong>Leave</strong> is what somebody has in the month, before any is taken; <strong>Taken</strong> is what was taken in it.</p>
  <?php if (!$rows): ?><p class="empty">No employees in this year.</p><?php else: ?>
  <div class="table-responsive"><table class="table table-sm month-table leave-table mb-0">
    <thead>
      <tr><th class="sticky-name" rowspan="2">Employee</th><th class="num" rowspan="2">Total</th><th class="num" rowspan="2">Taken</th><th class="num" rowspan="2">Left</th>
        <?php for ($index = 1; $index <= 12; $index++): $month = sprintf('%d-%02d', $year, $index); $name = date('M', mktime(0, 0, 0, $index, 1)); ?>
        <th colspan="2" class="month-start"><?php if ($month <= $current): ?><a href="<?= e(hr_url("/admin/leave/$month", $filter)) ?>"><?= $name ?></a><?php else: ?><?= $name ?><?php endif ?></th><?php endfor ?></tr>
      <tr><?php for ($index = 1; $index <= 12; $index++): ?><th class="num month-start">Leave</th><th class="num">Taken</th><?php endfor ?></tr>
    </thead>
    <?php foreach ($rows as ['employee' => $employee, 'months' => $months, 'total' => $total, 'taken' => $taken, 'left' => $left]): ?>
    <tr><td class="sticky-name"><a href="<?= hr_url("/admin/master/{$employee['id']}") ?>"><?= e($employee['name']) ?></a><div class="small text-secondary"><?= e($employee['code'] . ' · ' . $employee['department']) ?></div></td>
      <td class="num"><?= $number($total) ?></td><td class="num"><?= $taken ? '<strong>' . days($taken) . '</strong>' : '–' ?></td><td class="num"><strong><?= $number($left) ?></strong></td>
      <?php foreach ($months as $month): ?>
      <td class="num month-start"<?= $month['is_entered'] ? ' title="Entered by an admin"' : '' ?>><?= $month['has'] === null ? '' : $number($month['has']) ?><?= $month['is_entered'] ? '<span class="entered">*</span>' : '' ?></td>
      <td class="num"><?= $month['taken'] ? '<strong>' . days($month['taken']) . '</strong>' : '' ?></td>
      <?php endforeach ?></tr>
    <?php endforeach ?>
  </table></div>
  <p class="form-text mb-0">* This number was entered or imported. All others follow the <a href="<?= hr_url('/admin/settings') ?>">settings</a>: <?= days($settings['leave_per_month']) ?> days per month, for the first time <?= $settings['leave_wait_months'] ?> month(s) after joining (joined in March: in <?= date('F', mktime(0, 0, 0, 3 + $settings['leave_wait_months'], 1)) ?>).</p>
  <?php endif ?>
</div>
<div class="row g-3 no-print" id="import">
  <div class="col-lg-6"><form method="post" action="<?= hr_url('/admin/leave/import') ?>" enctype="multipart/form-data" class="panel h-100"><?= csrf() ?>
    <h2>Import a register</h2>
    <p>Excel file with <strong>Name</strong> or <strong>Employee ID</strong>, and for every month its leave and what was taken: <strong>Jan, Taken, Feb, Taken</strong> and so on. The Excel of this page has this format too.</p>
    <div class="row g-3 align-items-end">
      <div class="col-md-8"><label class="form-label required" for="file">Excel file</label><input class="form-control" type="file" id="file" name="file" accept=".xlsx,.xls,.csv" required></div>
      <?= field('year', 'Year', (string) $year, ['required' => true, 'inputmode' => 'numeric', 'pattern' => '20[0-9]{2}', 'width' => 'col-md-4']) ?>
      <div class="col-12"><button class="btn btn-primary">Import register</button></div>
    </div>
    <p class="form-text mb-0">Empty cells change nothing. You can import a corrected file again.</p></form></div>
  <div class="col-lg-6"><form method="post" action="<?= hr_url('/admin/leave/balances') ?>" enctype="multipart/form-data" class="panel h-100"><?= csrf() ?>
    <h2>Import only the balance of one month</h2>
    <p>Excel file with the columns <strong>Employee ID</strong> and <strong>Leave balance</strong>, such as 7.5. The balance includes the leave added in this month, and nothing that was taken in it is subtracted yet.</p>
    <div class="row g-3 align-items-end">
      <div class="col-md-7"><label class="form-label required" for="balancefile">Excel file</label><input class="form-control" type="file" id="balancefile" name="file" accept=".xlsx,.xls,.csv" required></div>
      <?= field('month', 'Balance of the month', Month::add($current, -1), ['type' => 'month', 'required' => true, 'width' => 'col-md-5']) ?>
      <div class="col-12"><button class="btn btn-outline-primary">Import balances</button></div>
    </div></form></div>
</div>
