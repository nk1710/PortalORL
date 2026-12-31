<?php
use Attendance\Month;
use Attendance\Services\Employees;
use Attendance\Services\Files;
use Attendance\Services\Payroll;
use Attendance\Branches;
use Attendance\TableForm;
use MedCare\Clock;
use MedCare\Units;
$isFinal = ($state['status'] ?? '') === 'FINAL';
$address = "/admin/salary/$month";
$sum = static fn (string $key): int => array_sum(array_column($slips, $key));
$person = static fn (string ...$texts): string
    => '<div class="small text-secondary">' . e(implode(' · ', array_filter($texts))) . '</div>';
$form = new TableForm();
$tick = static fn (string $key, string $label, int $id, string $name): string => '<input class="form-check-input me-1" type="checkbox" name="'
    . $key . '[]" value="' . $id . '" aria-label="' . $label . ' of ' . e($name) . '"' . $form->ticked($key, $id, (bool) $employees[$id]["has_$key"]) . '>';
$plain = static fn (?int $amount): string => $amount === null ? '' : str_replace('.00', '', ltrim(Units::formatMoney($amount), '₹'));
$moneyInput = static fn (string $key, string $label, int $id, string $name, ?int $amount, ?int $counted = null): string
    => '<input class="form-control form-control-sm number-input is-money" name="' . $key . '[' . $id . ']" value="' . $form->value($key, $id, $plain($amount))
    . '" placeholder="' . $plain($counted) . '" inputmode="decimal" aria-label="' . $label . ' of ' . e($name) . '">';
$grossInput = static fn (int $id, string $name, ?int $gross): string => $moneyInput('gross', 'Monthly gross', $id, $name, $gross);
$daysInput = static fn (string $key, string $label, int $id, string $name, ?int $entered, ?int $counted): string
    => '<input class="form-control form-control-sm number-input" name="' . $key . '[' . $id . ']" value="' . $form->value($key, $id, $entered === null ? '' : days($entered))
    . '" placeholder="' . ($counted === null ? '' : days($counted)) . '" inputmode="decimal" aria-label="' . $label . ' of ' . e($name) . '">';
?>
<div class="page-head"><h1>Salary <?= e(Month::name($month)) ?></h1>
  <?php if ($state): ?><span class="badge text-bg-<?= $isFinal ? 'success' : 'warning' ?>"><?= $isFinal ? 'Final' : 'Draft' ?></span><?php endif ?>
  <div class="d-flex gap-2 flex-wrap ms-auto">
    <?php if ($isOutdated): ?><form method="post" action="<?= hr_url("$address/calculate") ?>"><?= csrf() ?><button class="btn btn-primary">Calculate again</button></form><?php endif ?>
    <?php if ($state && !$isFinal && $slips && Clock::today() > Month::last($month)): ?><form method="post" action="<?= hr_url("$address/finalize") ?>" data-confirm="Make the salary of <?= e(Month::name($month)) ?> final? Employees can then see their payslips, and the attendance of this month is closed.<?= $without && $branch === '' ? ' ' . count($without) . ' employee(s) get no salary, see the end of the page.' : '' ?>"><?= csrf() ?><button class="btn btn-primary">Make final</button></form><?php endif ?>
  </div></div>
<?php if ($slips): ?><p class="text-secondary">Click a name to open the payslip<?= $isFinal ? '.' : ', or to add a bonus or another deduction. '
    . ($lastPunch === null ? 'There are no punches in this month.' : 'The days follow from the punches until ' . show_datetime($lastPunch) . '.') ?></p><?php endif ?>
<?php foreach ($warnings as $warning): ?><div class="alert alert-warning py-2"><?= e($warning) ?></div><?php endforeach ?>
<?php if (!$state): ?><div class="panel"><p class="empty">There is no attendance in this month yet. <a href="<?= hr_url('/admin/import') ?>">Import the punches</a>, and the salary is made by itself.</p></div>
<?php elseif (!$slips): ?><div class="panel"><p class="empty"><?= $without ? 'Nobody has attendance in this month yet.' : 'No payslips here.' ?><?php if ($branch !== ''): ?> <a href="<?= hr_url($address) ?>">All branches</a><?php endif ?></p></div><?php else: ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Employees</div><div class="value"><?= count($slips) ?></div><?php if ($without): ?><a class="small" href="#without"><?= count($without) ?> without salary</a><?php endif ?></div></div>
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
<?php endif ?>
<?php if ($state && !$isFinal): ?><form method="post" action="<?= e(hr_url($address, array_filter(['branch' => $branch]))) ?>"><?= csrf() ?><?php endif ?>
<?php if ($slips): ?>
<?php if (!$isFinal): ?>
<div class="panel d-flex flex-wrap align-items-center gap-3">
  <div class="flex-grow-1 salary-help"><strong>Change the salary, the days, PF and ESIC in the table. Then press Save.</strong>
    <div class="form-text mt-0"><strong>Monthly gross:</strong> a new amount counts from this month on, until you change it again.
      <strong>Monthly off:</strong> the grey number is that of the employee, or as many as the month has Sundays. <strong>Holidays:</strong> the grey number is from the list of holidays. Type more or fewer for one employee.
      <strong>Leave:</strong> <?php if ($settings['leave_adjusts'] && $month >= $settings['leave_adjusts_from']): ?>absent days use up the leave that somebody has left, unless you type the paid days. <?php endif ?>Change it on the page <a href="<?= hr_url("/admin/leave/$month") ?>">Leave of the month</a>. <strong>Paid days:</strong> the grey number was counted from the attendance. Type the right number for this month, or clear the box to count again.
      <strong>Advance:</strong> the grey number follows the <a href="<?= hr_url('/admin/advances') ?>">advance register</a>. Type more, less or 0 for this month only.
      <strong>PF and ESIC:</strong> tick to deduct, untick to stop, also in later months.
      <?php if ($month < $settings['pf_esi_from']): ?><strong>Nothing is deducted before <?= e(Month::name($settings['pf_esi_from'])) ?>; change this in the settings.</strong><?php endif ?>
      ESIC is only deducted up to a gross of <?= money($settings['esi_limit']) ?>.</div></div>
  <label class="form-check mb-0"><input class="form-check-input" type="checkbox" data-tick-all="pf[]"> PF for all</label>
  <label class="form-check mb-0"><input class="form-check-input" type="checkbox" data-tick-all="esi[]"> ESIC for all</label>
  <button class="btn btn-primary">Save</button>
</div><?php endif ?>
<div class="panel"><div class="table-responsive"><table class="table align-middle wide-table mb-0">
  <thead><tr><th>Employee</th><th class="num">Monthly gross</th><th class="num">Present</th><th class="num">Monthly off</th><th class="num">Holidays</th><th class="num">Leave</th><th class="num">Paid days</th><th class="num">Advance</th><th class="num">Net salary</th><th class="num">PF</th><th class="num">ESIC</th><th class="num">Basic</th><th class="num">HRA</th><th class="num">Special</th><th class="num">Extra</th><th class="num">PF (employer)</th><th class="num">ESIC (employer)</th><th class="num">Other deduction</th></tr></thead>
  <?php foreach ($slips as $slip): $days = $slip['details']['days']; $id = $slip['employee_id']; $name = $slip['details']['name']; ?>
  <tr><td><a href="<?= hr_url("/admin/payslips/{$slip['id']}") ?>"><?= e($name) ?></a><?= $person($slip['details']['code'], $slip['details']['department'], Payroll::branchLabel($slip), $employees[$id]['employment'] === 'PART' ? Employees::employmentLabel($employees[$id]) : '') ?></td>
    <td class="num"><?= $isFinal ? money($slip['gross']) : $grossInput($id, $name, $slip['gross']) ?></td><td class="num"><?= days($days['worked']) ?></td>
    <td class="num"><?= $isFinal ? days($days['off']) : $daysInput('off', 'Monthly off', $id, $name, $numbers[$id]['days_off'] ?? null, $days['off']) ?></td>
    <td class="num"><?= $isFinal ? days($days['holidays']) : $daysInput('holidays', 'Holidays', $id, $name, $numbers[$id]['holidays'] ?? null, $days['holidays']) ?></td>
    <td class="num"><?= days($days['leave']) ?><?php if ($days['auto_leave'] ?? 0): ?><div class="small text-secondary text-nowrap"><?= days($days['auto_leave']) ?> for absence</div><?php endif ?></td>
    <td class="num text-nowrap"><?php if ($isFinal): ?><?= days($slip['paid_halves']) ?> / <?= days($slip['total_halves']) ?><?php else: ?><div class="paid-days"><?= $daysInput('paid', 'Paid days', $id, $name, $slip['manual_halves'], $days['paid']) ?> / <?= Month::days($month) ?></div><?php endif ?></td>
    <?php $left = $slip['details']['advance']['left'] ?? null; ?>
    <td class="num"><?= $isFinal || ($left === null && $slip['advance_manual'] === null) ? money_or_dash($slip['advance']) : $moneyInput('advance', 'Advance', $id, $name, $slip['advance_manual'], $slip['advance']) ?><?php if ($left): ?><div class="small text-secondary text-nowrap"><?= money($left) ?> left</div><?php endif ?></td>
    <td class="num"><strong><?= money($slip['net']) ?></strong></td>
    <td class="num text-nowrap"><?= ($isFinal ? '' : $tick('pf', 'PF', $id, $name)) . money_or_dash($slip['pf']) ?></td><td class="num text-nowrap"><?= ($isFinal ? '' : $tick('esi', 'ESIC', $id, $name)) . money_or_dash($slip['esi']) ?></td>
    <td class="num"><?= money($slip['basic_pay']) ?></td><td class="num"><?= money($slip['hra_pay']) ?></td><td class="num"><?= money($slip['special_pay']) ?></td><td class="num"><?= money_or_dash($slip['extra_pay'] + $slip['addition']) ?></td>
    <td class="num"><?= money_or_dash($slip['employer_pf']) ?></td><td class="num"><?= money_or_dash($slip['employer_esi']) ?></td><td class="num"><?= money_or_dash($slip['deduction']) ?></td></tr>
  <?php endforeach ?>
  <tfoot><tr><th>Total</th><th class="num"><?= money($sum('gross')) ?></th><th colspan="5"></th><th class="num"><?= money_or_dash($sum('advance')) ?></th><th class="num"><?= money($sum('net')) ?></th><th class="num"><?= money_or_dash($sum('pf')) ?></th><th class="num"><?= money_or_dash($sum('esi')) ?></th>
    <th class="num"><?= money($sum('basic_pay')) ?></th><th class="num"><?= money($sum('hra_pay')) ?></th><th class="num"><?= money($sum('special_pay')) ?></th><th class="num"><?= money_or_dash($sum('extra_pay') + $sum('addition')) ?></th><th class="num"><?= money_or_dash($sum('employer_pf')) ?></th><th class="num"><?= money_or_dash($sum('employer_esi')) ?></th><th class="num"><?= money_or_dash($sum('deduction')) ?></th></tr></tfoot>
</table></div>
<p class="form-text"><?= e($holidays) ?>. Paid days are present days, monthly off, holidays and leave together, up to the days of the month. Days that were entered by hand or came with a salary sheet can differ.
  <?php if ($settings['count_days'] === 'PUNCH'): ?>Every day with a punch counts as present, also with only one punch. This can be changed in the <a href="<?= hr_url('/admin/settings') ?>">settings</a>.<?php endif ?></p>
<?php if (!$isFinal): ?><button class="btn btn-primary">Save</button><?php endif ?></div>
<?php endif ?>
<?php if ($without): ?>
<div class="panel" id="without"><h2>Without salary in this month (<?= count($without) ?>)</h2>
  <p class="text-secondary">These employees have no attendance in <?= e(Month::name($month)) ?>, or no monthly salary is entered for them.<?= $isFinal ? '' : ' To pay somebody anyway, type the paid days here and press Save.' ?></p>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Employee</th><th class="num">Monthly gross</th><?php if (!$isFinal): ?><th class="num">Paid days</th><?php endif ?></tr></thead>
    <?php foreach ($without as $employee): ?>
    <tr><td><a href="<?= e(hr_url("/admin/attendance/{$employee['id']}", ['month' => $month])) ?>"><?= e($employee['name']) ?></a><?= $person($employee['code'], $employee['department'], Branches::label($employee['branch'])) ?></td>
      <td class="num"><?= $isFinal ? money_or_dash($employee['gross']) : $grossInput($employee['id'], $employee['name'], $employee['gross']) ?></td>
      <?php if (!$isFinal): ?><td class="num text-nowrap"><div class="paid-days"><?= $daysInput('paid', 'Paid days', $employee['id'], $employee['name'], null, null) ?> / <?= Month::days($month) ?></div></td><?php endif ?></tr>
    <?php endforeach ?>
  </table></div>
  <?php if (!$isFinal): ?><button class="btn btn-primary mt-3">Save</button><?php endif ?></div>
<?php endif ?>
<?php if ($state && !$isFinal): ?><?= $form->end() ?></form><?php endif ?>
<?php if ($isFinal): ?>
<form method="post" action="<?= hr_url("$address/reopen") ?>" class="panel" data-confirm="Open this month again?"><?= csrf() ?>
  <h2>Correct a final month</h2>
  <div class="row g-3 align-items-end"><?= field('reason', 'Reason', '', ['required' => true, 'minlength' => 3, 'maxlength' => 300, 'width' => 'col-md-8']) ?>
    <div class="col-md-4"><button class="btn btn-outline-danger">Open again</button></div></div></form>
<?php endif ?>
