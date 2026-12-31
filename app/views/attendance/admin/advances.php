<?php
use Attendance\Month;
use Portal\Request;
$sum = static fn (string $key): int => array_sum(array_column($rows, $key));
$filter = array_filter(['q' => $text, 'status' => $isOpenOnly ? 'open' : '']);
?>
<div class="page-head"><h1>Advance register</h1>
  <a class="btn btn-outline-primary" href="<?= e(hr_url('/admin/advances/export', $filter)) ?>">Excel</a></div>
<div class="row g-3 mb-3">
  <div class="col-4"><div class="tile"><div class="label">Advances given</div><div class="value"><?= money($sum('amount')) ?></div></div></div>
  <div class="col-4"><div class="tile"><div class="label">Deducted</div><div class="value"><?= money($sum('deducted')) ?></div></div></div>
  <div class="col-4"><div class="tile"><div class="label">Left</div><div class="value"><?= money($sum('left')) ?></div></div></div>
</div>
<form method="post" class="panel"><?= csrf() ?>
  <h2>Add an advance</h2>
  <div class="row g-3">
    <div class="col-md-6"><label class="form-label required" for="employee_id">Employee</label>
      <select class="form-select" id="employee_id" name="employee_id" required><option value="">Please choose</option>
        <?php foreach ($employees as $employee): ?><option value="<?= $employee['id'] ?>"<?= selected((string) $employee['id'] === Request::form('employee_id')) ?>><?= e("{$employee['name']} ({$employee['code']})") ?></option><?php endforeach ?></select></div>
    <div class="w-100 m-0"></div>
    <?= view('attendance/admin/advance_fields', ['advance' => [], 'today' => $today]) ?>
    <div class="col-12"><button class="btn btn-primary">Add advance</button></div>
  </div></form>
<form method="get" class="filters">
  <input class="form-control" type="search" name="q" value="<?= e($text) ?>" placeholder="Name or employee ID" aria-label="Search">
  <select class="form-select" name="status" data-submit aria-label="Status"><option value="">All advances</option><option value="open"<?= selected($isOpenOnly) ?>>Not paid back yet</option></select>
  <button class="btn btn-outline-primary">Search</button>
</form>
<div class="panel">
  <?php if (!$rows): ?><p class="empty">No advances here.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Date</th><th>Employee</th><th>Reason</th><th class="num">Advance</th><th class="num">Per month</th><th class="num">Deducted</th><th class="num">Left</th><th></th></tr></thead>
    <?php foreach ($rows as $row): ?>
    <tr><td class="text-nowrap"><?= show_date($row['day']) ?></td>
      <td><a href="<?= hr_url("/admin/master/{$row['employee_id']}") ?>"><?= e($row['name']) ?></a><div class="small text-secondary"><?= e("{$row['code']} · {$row['department']}") ?></div></td>
      <td><?= e($row['reason']) ?></td><td class="num"><?= money($row['amount']) ?></td>
      <td class="num"><?= $row['monthly'] === null ? 'All at once' : money($row['monthly']) ?><div class="small text-secondary text-nowrap">from <?= e(Month::name($row['from_month'])) ?></div></td>
      <td class="num"><?= money_or_dash($row['deducted']) ?></td>
      <td class="num"><?= $row['left'] ? '<strong>' . money($row['left']) . '</strong>' : '<span class="badge text-bg-success">Paid back</span>' ?></td>
      <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= hr_url("/admin/advances/{$row['id']}") ?>">Change</a></td></tr>
    <?php endforeach ?>
    <tfoot><tr><th colspan="3">Total</th><th class="num"><?= money($sum('amount')) ?></th><th></th><th class="num"><?= money($sum('deducted')) ?></th><th class="num"><?= money($sum('left')) ?></th><th></th></tr></tfoot>
  </table></div>
  <?php endif ?>
  <p class="form-text mb-0">The salaries deduct the advances by themselves, the oldest one first. The amounts of drafts are included. To deduct more or less in one month, change the column <strong>Advance</strong> of the <a href="<?= hr_url('/admin/salary') ?>">salary table</a>.</p>
</div>
