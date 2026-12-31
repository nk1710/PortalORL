<?php
use Attendance\Month;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Payroll;
use MedCare\Units;
[$earnings, $deductions] = Payroll::lines($slip);
$isFinal = $slip['status'] === 'FINAL';
$details = $slip['details'];
$tables = [['Earnings', $earnings, 'Total earnings', $slip['earnings']], ['Deductions', $deductions, 'Total deductions', $slip['deductions']]];
$amount = static fn (int $paise): string => $paise ? Units::rupees($paise) : '';
?>
<div class="page-head"><div><h1><?= e($details['name']) ?></h1><span class="text-secondary"><?= e(implode(' · ', array_filter([$details['code'], $details['designation'], Employees::employmentLabel($details), Payroll::branchLabel($slip)]))) ?></span></div>
  <div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= hr_url("/admin/salary/{$slip['month']}") ?>">Back to <?= e(Month::name($slip['month'])) ?></a>
    <a class="btn btn-primary" href="<?= hr_url("/admin/payslips/{$slip['id']}/pdf") ?>">Payslip PDF</a></div></div>
<div class="panel">
  <p>Paid days: <strong><?= days($slip['paid_halves']) ?> of <?= days($slip['total_halves']) ?></strong> · Worked <?= days($details['days']['worked']) ?> · Paid leave <?= days($details['days']['leave']) ?><?= ($details['days']['auto_leave'] ?? 0) ? ' (' . days($details['days']['auto_leave']) . ' for absence)' : '' ?> · Days off <?= days($details['days']['off']) ?> · Holidays <?= days($details['days']['holidays']) ?> · Absent <?= days($details['days']['absent']) ?><?= $details['days']['late_cut'] ? ' · Cut for being late ' . days($details['days']['late_cut']) : '' ?>
    · <a href="<?= e(hr_url("/admin/attendance/{$slip['employee_id']}", ['month' => $slip['month']])) ?>">Attendance</a></p>
  <div class="row g-4"><?php foreach ($tables as [$title, $lines, $totalLabel, $total]): ?>
    <div class="col-md-6"><table class="table mb-0"><thead><tr><th><?= $title ?></th><th></th></tr></thead>
      <?php foreach ($lines as $label => $value): ?><tr><td><?= e($label) ?></td><td class="num"><?= money($value) ?></td></tr><?php endforeach ?>
      <tfoot><tr><th><?= $totalLabel ?></th><th class="num"><?= money($total) ?></th></tr></tfoot></table></div><?php endforeach ?></div>
  <p class="net-salary">Net salary <strong><?= money($slip['net']) ?></strong></p>
  <?php if ($details['advance']['left'] ?? 0): ?><p class="mb-1">Advance that is left after this month: <strong><?= money($details['advance']['left']) ?></strong> (<a href="<?= e(hr_url('/admin/advances', ['q' => $details['code']])) ?>">advance register</a>)</p><?php endif ?>
  <p class="text-secondary mb-0"><?= e(Files::words(intdiv($slip['net'], 100))) ?>. The employer pays PF <?= money($slip['employer_pf']) ?> and ESIC <?= money($slip['employer_esi']) ?> in addition.</p>
</div>
<?php if (!$isFinal): ?>
<form method="post" action="<?= hr_url("/admin/payslips/{$slip['id']}/days") ?>" class="panel"><?= csrf() ?>
  <h2>Set paid days by hand</h2>
  <p class="text-secondary">Pay for this many days. The salary is shared over the <?= Month::days($slip['month']) ?> days of <?= e(Month::name($slip['month'])) ?>, so pay = gross ÷ <?= Month::days($slip['month']) ?> × paid days. Leave the box empty to use the attendance instead.</p>
  <div class="row g-3 align-items-end">
    <?= field('paid_days', 'Paid days', ($slip['manual_halves'] ?? null) === null ? '' : days($slip['manual_halves']), ['inputmode' => 'decimal', 'width' => 'col-6 col-md-3', 'placeholder' => days($slip['paid_halves'])]) ?>
    <div class="col-6 col-md-3"><button class="btn btn-primary w-100">Save days</button></div>
  </div>
  <?php if (($slip['manual_halves'] ?? null) !== null): ?><p class="small text-secondary mb-0">Set by hand to <?= days($slip['manual_halves']) ?> day(s). Clear the box and save to use the attendance again.</p><?php endif ?>
</form>
<form method="post" class="panel"><?= csrf() ?>
  <h2>Add or deduct an amount in this month</h2>
  <p class="text-secondary">For example bonus, arrears or overtime, and TDS. An advance belongs in the <a href="<?= hr_url('/admin/advances') ?>">advance register</a>, which deducts it by itself. The text is printed on the payslip. The amounts stay when the salary is calculated again.</p>
  <div class="row g-3">
    <?= field('addition', 'Add (₹)', $amount($slip['addition']), ['inputmode' => 'decimal', 'width' => 'col-4 col-md-3']) ?>
    <?= field('addition_note', 'What for', $slip['addition_note'], ['maxlength' => 40, 'width' => 'col-8 col-md-9']) ?>
    <?= field('deduction', 'Deduct (₹)', $amount($slip['deduction']), ['inputmode' => 'decimal', 'width' => 'col-4 col-md-3']) ?>
    <?= field('deduction_note', 'What for', $slip['deduction_note'], ['maxlength' => 40, 'width' => 'col-8 col-md-9']) ?>
    <div class="col-12"><button class="btn btn-primary">Save</button></div>
  </div></form>
<?php endif ?>
