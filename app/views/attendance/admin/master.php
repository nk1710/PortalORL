<?php
use Attendance\Branches;
use Attendance\Services\MasterData;
use MedCare\Page;
$filter = array_filter(['q' => $text, 'branch' => $branch, 'department' => $department ?: '', 'status' => $status]);
$isLong = ['permanent_address' => 1, 'current_address' => 1, 'assets' => 1, 'remarks' => 1];
$show = static fn (string $kind, mixed $value): string => match (true) {
    $value === null, $value === '' => '',
    $kind === 'date' => show_date($value),
    $kind === 'money' => money($value),
    default => e($value),
};
?>
<div class="page-head"><h1>Master data</h1><div class="d-flex gap-2 flex-wrap ms-auto">
  <a class="btn btn-outline-primary" href="<?= e(hr_url('/admin/master/export', $filter)) ?>">Excel</a>
  <a class="btn btn-outline-primary" href="<?= hr_url('/admin/master/import') ?>">Import from Excel</a>
  <a class="btn btn-primary" href="<?= hr_url('/admin/employees/new') ?>">New employee</a></div></div>
<form method="get" class="filters">
  <input class="form-control" type="search" name="q" value="<?= e($text) ?>" placeholder="Name or employee ID" aria-label="Search">
  <select class="form-select" name="branch" data-submit aria-label="Unit"><option value="">All units</option>
    <?php foreach (Branches::ALL as $slug => $label): ?><option value="<?= e($slug) ?>"<?= selected($slug === $branch) ?>><?= e($label) ?></option><?php endforeach ?></select>
  <select class="form-select" name="department" data-submit aria-label="Department"><option value="">All departments</option>
    <?php foreach ($departments as $id => $label): ?><option value="<?= $id ?>"<?= selected($id === $department) ?>><?= e($label) ?></option><?php endforeach ?></select>
  <select class="form-select" name="status" data-submit aria-label="Status"><?php foreach (['active' => 'Working', 'left' => 'Left', 'all' => 'All'] as $key => $label): ?><option value="<?= $key ?>"<?= selected($key === $status) ?>><?= $label ?></option><?php endforeach ?></select>
  <button class="btn btn-outline-primary">Search</button>
</form>
<div class="panel">
  <p class="text-secondary">Click a name to open the profile with all details and documents.</p>
  <?php if (!$page->items): ?><p class="empty">No employees found.</p><?php else: ?>
  <div class="table-responsive"><table class="table table-sm align-middle master-table mb-0">
    <thead><tr><?php foreach (MasterData::COLUMNS as $key => ['label' => $label, 'kind' => $kind]): ?><th class="<?= $key === 'name' ? 'sticky-name' : ($kind === 'money' ? 'num' : '') ?>"><?= e($label) ?></th><?php endforeach ?></tr></thead>
    <?php foreach ($page->items as $index => $employee): ?>
    <tr><?php foreach (MasterData::row($employee, ($page->number - 1) * Page::SIZE + $index + 1) as $key => $value): $kind = MasterData::COLUMNS[$key]['kind']; ?>
      <?php if ($key === 'name'): ?><td class="sticky-name"><a href="<?= hr_url("/admin/master/{$employee['id']}") ?>"><strong><?= e($value) ?></strong></a></td>
      <?php else: ?><td class="<?= $kind === 'money' ? 'num' : (isset($isLong[$key]) ? 'long-text' : 'text-nowrap') ?>"><?= $show($kind, $value) ?></td><?php endif ?>
    <?php endforeach ?></tr>
    <?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php endif ?>
</div>
