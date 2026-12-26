<?php
use Attendance\Month;
use Attendance\Services\Files;
use Attendance\Services\Payroll;
use Attendance\Branches;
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
<?php if (!$isFinal): ?><form method="post" action="<?= e(hr_url("$address/table", array_filter(['branch' => $branch]))) ?>"><?= csrf() ?>
<div class="panel d-flex flex-wrap align-items-center gap-3">
  <div class="flex-grow-1 salary-help"><strong>Week off, PF and ESIC</strong> can be changed in the table. Then press Save.
    <div class="form-text mt-0"><strong>Week off:</strong> a grey number was counted from the attendance. Type the right number of days for this month, or clear the box to count again.
      <strong>PF and ESIC:</strong> tick to deduct, untick to stop. This also counts for later months.
      <?php if ($month < $settings['pf_esi_from']): ?><strong>Nothing is deducted before <?= e(Month::name($settings['pf_esi_from'])) ?>; change this in the settings.</strong><?php endif ?>
      ESIC is only deducted up to a gross of <?= money($settings['esi_limit']) ?>.</div></div>
  <label class="form-check mb-0"><input class="form-check-input" type="checkbox" data-tick-all="pf[]"> PF for all</label>
  <label class="form-check mb-0"><input class="form-check-input" type="checkbox" data-tick-all="esi[]"> ESIC for all</label>
  <button class="btn btn-primary">Save</button>
</div><?php endif ?>
<div class="panel"><div class="table-responsive"><table class="table align-middle wide-table mb-0">
  <thead><tr><th>Employee</th><th class="num">Monthly gross</th><th class="num">Present</th><th class="num">Week off</th><th class="num">Holidays</th><th class="num">Leave</th><th class="num">Paid days</th><th class="num">Net salary</th><th class="num">Basic</th><th class="num">HRA</th><th class="num">Special</th><th class="num">Extra</th><th class="num">PF</th><th class="num">ESIC</th><th class="num">PF (employer)</th><th class="num">ESIC (employer)</th><th class="num">Other deduction</th></tr></thead>
  <?php foreach ($slips as $slip): $days = $slip['details']['days']; $entered = $numbers[$slip['employee_id']]['days_off'] ?? null; ?>
  <tr><td><?php if (!$isFinal): ?><input type="hidden" name="shown[]" value="<?= $slip['employee_id'] ?>"><?php endif ?><a href="<?= hr_url("/admin/payslips/{$slip['id']}") ?>"><?= e($slip['details']['name']) ?></a><div class="small text-secondary"><?= e(implode(' · ', array_filter([$slip['details']['code'], $slip['details']['department'], Payroll::branchLabel($slip)]))) ?></div></td>
    <td class="num"><?= money($slip['gross']) ?></td><td class="num"><?= days($days['worked']) ?></td>
    <td class="num"><?php if ($isFinal): ?><?= days($days['off']) ?><?php else: ?><input class="form-control form-control-sm number-input" name="off[<?= $slip['employee_id'] ?>]" value="<?= $entered === null ? '' : days($entered) ?>" placeholder="<?= days($days['off']) ?>" inputmode="decimal" aria-label="Week off of <?= e($slip['details']['name']) ?>"><?php endif ?></td>
    <td class="num"><?= days($days['holidays']) ?></td><td class="num"><?= days($days['leave']) ?></td><td class="num text-nowrap"><?= days($slip['paid_halves']) ?> / <?= days($slip['total_halves']) ?></td><td class="num"><strong><?= money($slip['net']) ?></strong></td><td class="num"><?= money($slip['basic_pay']) ?></td><td class="num"><?= money($slip['hra_pay']) ?></td>
    <td class="num"><?= money($slip['special_pay']) ?></td><td class="num"><?= money_or_dash($slip['extra_pay'] + $slip['addition']) ?></td><td class="num text-nowrap"><?php if (!$isFinal): ?><input class="form-check-input me-1" type="checkbox" name="pf[]" value="<?= $slip['employee_id'] ?>" aria-label="PF of <?= e($slip['details']['name']) ?>"<?= checked((bool) $employees[$slip['employee_id']]['has_pf']) ?>><?php endif ?><?= money_or_dash($slip['pf']) ?></td><td class="num text-nowrap"><?php if (!$isFinal): ?><input class="form-check-input me-1" type="checkbox" name="esi[]" value="<?= $slip['employee_id'] ?>" aria-label="ESIC of <?= e($slip['details']['name']) ?>"<?= checked((bool) $employees[$slip['employee_id']]['has_esi']) ?>><?php endif ?><?= money_or_dash($slip['esi']) ?></td>
    <td class="num"><?= money_or_dash($slip['employer_pf']) ?></td><td class="num"><?= money_or_dash($slip['employer_esi']) ?></td><td class="num"><?= money_or_dash($slip['deduction']) ?></td></tr>
  <?php endforeach ?>
  <tfoot><tr><th>Total</th><th class="num"><?= money($sum('gross')) ?></th><th colspan="5"></th><th class="num"><?= money($sum('net')) ?></th><th class="num"><?= money($sum('basic_pay')) ?></th><th class="num"><?= money($sum('hra_pay')) ?></th><th class="num"><?= money($sum('special_pay')) ?></th>
    <th class="num"><?= money_or_dash($sum('extra_pay') + $sum('addition')) ?></th><th class="num"><?= money_or_dash($sum('pf')) ?></th><th class="num"><?= money_or_dash($sum('esi')) ?></th><th class="num"><?= money_or_dash($sum('employer_pf')) ?></th><th class="num"><?= money_or_dash($sum('employer_esi')) ?></th><th class="num"><?= money_or_dash($sum('deduction')) ?></th></tr></tfoot>
</table></div>
<p class="form-text"><?= e($holidays) ?>. Paid days are present days, week off, holidays and leave together, up to the days of the month. Days that were set by hand or came with a salary sheet can differ.</p>
<?php if (!$isFinal): ?><input type="hidden" name="complete" value="1"><button class="btn btn-primary">Save</button><?php endif ?></div>
<?php if (!$isFinal): ?></form><?php endif ?>
<?php endif ?>
<?php if ($isFinal): ?>
<form method="post" action="<?= hr_url("$address/reopen") ?>" class="panel" data-confirm="Open this month again?"><?= csrf() ?>
  <h2>Correct a final month</h2>
  <div class="row g-3 align-items-end"><?= field('reason', 'Reason', '', ['required' => true, 'minlength' => 3, 'maxlength' => 300, 'width' => 'col-md-8']) ?>
    <div class="col-md-4"><button class="btn btn-outline-danger">Open again</button></div></div></form>
<?php endif ?>
