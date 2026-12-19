<?php
use Attendance\Month;
use Attendance\Services\Files;
use Attendance\Services\Payroll;
use MedCare\Branches;
use MedCare\Clock;
$isFinal = ($state['status'] ?? '') === 'FINAL';
$address = "/admin/salary/$month";
$sum = static fn (string $key): int => array_sum(array_column($slips, $key));
?>
<div class="page-head"><h1>Salary <?= e(Month::name($month)) ?></h1>
  <?php if ($state): ?><span class="badge text-bg-<?= $isFinal ? 'success' : 'warning' ?>"><?= $isFinal ? 'Final' : 'Draft' ?></span><?php endif ?>
  <div class="d-flex gap-2 flex-wrap ms-auto">
    <?php if (!$isFinal): ?>
    <form method="post" action="<?= hr_url("$address/calculate") ?>"><?= csrf() ?><button class="btn btn-<?= $state && !$warnings ? 'outline-' : '' ?>primary"><?= $state ? 'Calculate again' : 'Calculate' ?></button></form>
    <?php if ($slips && Clock::today() > Month::last($month)): ?><form method="post" action="<?= hr_url("$address/finalize") ?>" data-confirm="Make the salary of <?= e(Month::name($month)) ?> final? Employees can then see their payslips, and the attendance of this month is closed."><?= csrf() ?><button class="btn btn-primary">Make final</button></form><?php endif ?>
    <?php endif ?>
  </div></div>
<?php if ($slips): ?><p class="text-secondary">Click a name to open the payslip<?= $isFinal ? '' : ', or to add a bonus or an advance' ?>.</p><?php endif ?>
<?php foreach ($warnings as $warning): ?><div class="alert alert-warning py-2"><?= e($warning) ?></div><?php endforeach ?>
<?php if (!$slips): ?><div class="panel"><p class="empty"><?= $state ? 'No payslips here.' : 'This month is not calculated yet.' ?></p></div><?php else: ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Employees</div><div class="value"><?= count($slips) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Net salaries to pay</div><div class="value"><?= money($sum('net')) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">PF (employee + employer)</div><div class="value"><?= money($sum('pf') + $sum('employer_pf')) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">ESIC (employee + employer)</div><div class="value"><?= money($sum('esi') + $sum('employer_esi')) ?></div></div></div>
</div>
<div class="filters">
  <form method="get"><select class="form-select" name="branch" data-submit aria-label="Branch"><option value="">All branches</option>
    <?php foreach (Branches::ALL as $slug => $label): ?><option value="<?= e($slug) ?>"<?= selected($slug === $branch) ?>><?= e($label) ?></option><?php endforeach ?></select></form>
  <span class="text-secondary ms-2">Download:</span>
  <?php foreach (Files::LISTS as $list => $label): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(hr_url("$address/export/$list", ['branch' => $branch])) ?>"><?= e($label) ?></a><?php endforeach ?>
  <a class="btn btn-sm btn-outline-primary" href="<?= e(hr_url("$address/payslips", ['branch' => $branch])) ?>">All payslips (PDF)</a>
</div>
<div class="panel"><div class="table-responsive"><table class="table align-middle wide-table mb-0">
  <thead><tr><th>Employee</th><th>Branch</th><th class="num">Monthly gross</th><th class="num">Paid days</th><th class="num">Net salary</th><th class="num">Basic</th><th class="num">HRA</th><th class="num">Special</th><th class="num">Extra</th><th class="num">PF</th><th class="num">ESIC</th><th class="num">PF (employer)</th><th class="num">ESIC (employer)</th><th class="num">Other deduction</th></tr></thead>
  <?php foreach ($slips as $slip): ?>
  <tr><td><a href="<?= hr_url("/admin/payslips/{$slip['id']}") ?>"><?= e($slip['details']['name']) ?></a><div class="small text-secondary"><?= e($slip['details']['code'] . ' · ' . $slip['details']['department']) ?></div></td><td><?= e(Payroll::branchLabel($slip)) ?></td>
    <td class="num"><?= money($slip['gross']) ?></td><td class="num"><?= days($slip['paid_halves']) ?> / <?= days($slip['total_halves']) ?></td><td class="num"><strong><?= money($slip['net']) ?></strong></td><td class="num"><?= money($slip['basic_pay']) ?></td><td class="num"><?= money($slip['hra_pay']) ?></td>
    <td class="num"><?= money($slip['special_pay']) ?></td><td class="num"><?= money_or_dash($slip['extra_pay'] + $slip['addition']) ?></td><td class="num"><?= money_or_dash($slip['pf']) ?></td><td class="num"><?= money_or_dash($slip['esi']) ?></td>
    <td class="num"><?= money_or_dash($slip['employer_pf']) ?></td><td class="num"><?= money_or_dash($slip['employer_esi']) ?></td><td class="num"><?= money_or_dash($slip['deduction']) ?></td></tr>
  <?php endforeach ?>
  <tfoot><tr><th colspan="2">Total</th><th class="num"><?= money($sum('gross')) ?></th><th></th><th class="num"><?= money($sum('net')) ?></th><th class="num"><?= money($sum('basic_pay')) ?></th><th class="num"><?= money($sum('hra_pay')) ?></th><th class="num"><?= money($sum('special_pay')) ?></th>
    <th class="num"><?= money_or_dash($sum('extra_pay') + $sum('addition')) ?></th><th class="num"><?= money_or_dash($sum('pf')) ?></th><th class="num"><?= money_or_dash($sum('esi')) ?></th><th class="num"><?= money_or_dash($sum('employer_pf')) ?></th><th class="num"><?= money_or_dash($sum('employer_esi')) ?></th><th class="num"><?= money_or_dash($sum('deduction')) ?></th></tr></tfoot>
</table></div></div>
<?php endif ?>
<?php if ($isFinal): ?>
<form method="post" action="<?= hr_url("$address/reopen") ?>" class="panel" data-confirm="Open this month again?"><?= csrf() ?>
  <h2>Correct a final month</h2>
  <div class="row g-3 align-items-end"><?= field('reason', 'Reason', '', ['required' => true, 'minlength' => 3, 'maxlength' => 300, 'width' => 'col-md-8']) ?>
    <div class="col-md-4"><button class="btn btn-outline-danger">Open again</button></div></div></form>
<?php endif ?>
