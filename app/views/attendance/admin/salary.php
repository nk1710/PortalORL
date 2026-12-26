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
<form method="post" action="<?= hr_url('/admin/salary/import') ?>" enctype="multipart/form-data" class="panel mt-3">
  <?= csrf() ?>
  <h2>Import a salary sheet</h2>
  <p>Sets the monthly salary, the paid days and the deduction of everybody in the sheet, and calculates the month. You can change each payslip afterwards, or import a corrected sheet again.</p>
  <div class="row g-3 align-items-end">
    <div class="col-md-5"><label class="form-label required" for="file">Excel file</label><input class="form-control" type="file" id="file" name="file" accept=".xlsx,.xls,.csv" required></div>
    <?= field('month', 'Month', Month::add(Month::current(), -1), ['type' => 'month', 'required' => true, 'width' => 'col-md-4']) ?>
    <div class="col-md-3"><button class="btn btn-primary w-100">Import salaries</button></div>
  </div>
  <p class="form-text mt-3 mb-0">Use the salary sheet of the hospital as it is: Employee name (or Employee ID), Salary/month, Basic, WO, GH, worked days, paid leave, OT, Payable days, Deduction and Justification. The payable days of the sheet count instead of the attendance. Empty cells change nothing. To correct a month in Excel, open it, download &quot;Salary sheet&quot;, change it and import it here. HRA, special allowance, PF and ESIC follow the settings.</p>
</form>
