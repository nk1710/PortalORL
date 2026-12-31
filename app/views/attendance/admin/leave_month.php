<?php
use Attendance\Month;
use Attendance\TableForm;
$filter = array_filter(['branch' => $branch, 'department' => $department ?: '']);
$link = static fn (string $to): string => e(hr_url("/admin/leave/$to", $filter));
$isFinal = $status === 'FINAL';
$form = new TableForm();
?>
<div class="page-head"><h1>Leave of the month</h1>
  <div class="month-nav no-print"><a class="btn btn-outline-primary" href="<?= $link(Month::add($month, -1)) ?>" aria-label="Month before">‹</a>
    <strong><?= e(Month::name($month)) ?></strong>
    <?php if ($month < Month::current()): ?><a class="btn btn-outline-primary" href="<?= $link(Month::add($month, 1)) ?>" aria-label="Month after">›</a><?php endif ?></div>
  <a class="btn btn-outline-primary ms-auto" href="<?= e(hr_url('/admin/leave', ['year' => substr($month, 0, 4)] + $filter)) ?>">Leave register</a></div>
<?= view('attendance/admin/filters', ['branch' => $branch, 'department' => $department, 'departments' => $departments, 'hidden' => []]) ?>
<?php if (!$rows): ?><div class="panel"><p class="empty">No employees in this month.</p></div><?php else: ?>
<form method="post" class="panel"><?= csrf() ?>
  <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
    <div class="flex-grow-1"><strong>Leave</strong> is what somebody has in this month, before any is taken. A grey number follows from the rules; type another one to change it.
      <strong>Taken</strong> is all paid leave of the month. <?php if ($adjusts): ?>Its grey number has the absent days too, as long as leave is left. Type a number, also 0, to decide it yourself; clear it to count again.<?php endif ?>
      <div class="form-text mt-0"><?= $isFinal ? 'The salary of this month is final, so the leave taken cannot be changed.'
          : 'Leave that was taken is paid in the salary of this month' . ($status === 'DRAFT' ? ', which is calculated again when you save.' : '.') ?></div></div>
    <button class="btn btn-primary">Save</button></div>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Employee</th><th class="d-none d-md-table-cell">Joined</th><th class="num">Leave</th><th class="num">Taken</th><th class="num">Left</th><th></th></tr></thead>
    <?php foreach ($rows as ['employee' => $employee, 'has' => $has, 'entered' => $entered, 'dated' => $dated, 'adjusted' => $adjusted, 'undated' => $undated, 'taken' => $taken]): $id = $employee['id']; ?>
    <tr data-leave><td><a href="<?= hr_url("/admin/master/$id") ?>"><?= e($employee['name']) ?></a><div class="small text-secondary"><?= e($employee['code'] . ' · ' . $employee['department']) ?></div></td>
      <td class="text-nowrap d-none d-md-table-cell"><?= show_date($employee['joined_on']) ?></td>
      <td class="num"><input class="form-control form-control-sm number-input" name="has[<?= $id ?>]" value="<?= $form->value('has', $id, $entered === null ? '' : days($entered)) ?>" placeholder="<?= $has === null ? '' : days($has) ?>" inputmode="decimal" aria-label="Leave of <?= e($employee['name']) ?>"></td>
      <td class="num"><input class="form-control form-control-sm number-input"<?= $isFinal ? ' disabled' : ' name="taken[' . $id . ']"' ?> value="<?= $form->value('taken', $id, $undated === null ? '' : days($dated + $undated)) ?>" placeholder="<?= days($dated + $adjusted) ?>" inputmode="decimal" aria-label="Leave taken by <?= e($employee['name']) ?>"></td>
      <td class="num"><strong data-left><?= $has === null ? '–' : days($has - $taken) ?></strong></td>
      <td class="small text-secondary"><?= implode(', ', array_filter([$dated ? days($dated) . ' from approved requests' : '', $adjusted ? days($adjusted) . ' for absent days' : ''])) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <button class="btn btn-primary mt-3">Save</button>
  <?= $form->end() ?>
</form>
<?php endif ?>
