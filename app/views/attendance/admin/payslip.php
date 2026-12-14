<?php
use Attendance\Month;
use Attendance\Services\Files;
use Attendance\Services\Payroll;
use MedCare\Units;
[$earnings, $deductions] = Payroll::lines($slip);
$isFinal = $slip['status'] === 'FINAL';
$details = $slip['details'];
$tables = [['Earnings', $earnings, 'Total earnings', $slip['earnings']], ['Deductions', $deductions, 'Total deductions', $slip['deductions']]];
$amount = static fn (int $paise): string => $paise ? Units::rupees($paise) : '';
?>
<div class="page-head"><div><h1><?= e($details['name']) ?></h1><span class="text-secondary"><?= e("{$details['code']} · {$details['designation']} · " . Payroll::branchLabel($slip)) ?></span></div>
  <div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= hr_url("/admin/salary/{$slip['month']}") ?>">Back to <?= e(Month::name($slip['month'])) ?></a>
    <a class="btn btn-primary" href="<?= hr_url("/admin/payslips/{$slip['id']}/pdf") ?>">Payslip PDF</a></div></div>
<div class="panel">
  <p>Paid days: <strong><?= days($slip['paid_halves']) ?> of <?= days($slip['total_halves']) ?></strong> · Worked <?= days($details['days']['worked']) ?> · Paid leave <?= days($details['days']['leave']) ?> · Days off <?= days($details['days']['off']) ?> · Holidays <?= days($details['days']['holidays']) ?> · Absent <?= days($details['days']['absent']) ?><?= $details['days']['late_cut'] ? ' · Cut for being late ' . days($details['days']['late_cut']) : '' ?>
    · <a href="<?= e(hr_url("/admin/attendance/{$slip['employee_id']}", ['month' => $slip['month']])) ?>">Attendance</a></p>
  <div class="row g-4"><?php foreach ($tables as [$title, $lines, $totalLabel, $total]): ?>
    <div class="col-md-6"><table class="table mb-0"><thead><tr><th><?= $title ?></th><th></th></tr></thead>
      <?php foreach ($lines as $label => $value): ?><tr><td><?= e($label) ?></td><td class="num"><?= money($value) ?></td></tr><?php endforeach ?>
      <tfoot><tr><th><?= $totalLabel ?></th><th class="num"><?= money($total) ?></th></tr></tfoot></table></div><?php endforeach ?></div>
  <p class="net-salary">Net salary <strong><?= money($slip['net']) ?></strong></p>
  <p class="text-secondary mb-0"><?= e(Files::words(intdiv($slip['net'], 100))) ?>. The employer pays PF <?= money($slip['employer_pf']) ?> and ESIC <?= money($slip['employer_esi']) ?> in addition.</p>
</div>
<?php if (!$isFinal): ?>
<form method="post" class="panel"><?= csrf() ?>
  <h2>Add or deduct an amount in this month</h2>
  <p class="text-secondary">For example bonus, arrears or overtime, and advance or TDS. The text is printed on the payslip. The amounts stay when the salary is calculated again.</p>
  <div class="row g-3">
    <?= field('addition', 'Add (₹)', $amount($slip['addition']), ['inputmode' => 'decimal', 'width' => 'col-4 col-md-3']) ?>
    <?= field('addition_note', 'What for', $slip['addition_note'], ['maxlength' => 40, 'width' => 'col-8 col-md-9']) ?>
    <?= field('deduction', 'Deduct (₹)', $amount($slip['deduction']), ['inputmode' => 'decimal', 'width' => 'col-4 col-md-3']) ?>
    <?= field('deduction_note', 'What for', $slip['deduction_note'], ['maxlength' => 40, 'width' => 'col-8 col-md-9']) ?>
    <div class="col-12"><button class="btn btn-primary">Save</button></div>
  </div></form>
<?php endif ?>
