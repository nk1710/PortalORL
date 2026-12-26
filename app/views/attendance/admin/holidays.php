<?php use Attendance\Branches; ?>
<div class="page-head"><h1>Holidays</h1></div>
<div class="row g-3">
  <div class="col-lg-6"><form method="post" class="panel h-100"><?= csrf() ?>
    <h2>Add one holiday</h2>
    <div class="row g-3">
      <?= field('day', 'Date', '', ['type' => 'date', 'required' => true, 'width' => 'col-6']) ?>
      <?= choice('branch', 'Branch', ['' => 'All branches'] + Branches::ALL, '', 'col-6') ?>
      <?= field('name', 'Holiday', '', ['required' => true, 'maxlength' => 100, 'width' => 'col-12']) ?>
      <div class="col-12"><button class="btn btn-primary">Add</button></div>
    </div></form></div>
  <div class="col-lg-6"><form method="post" action="<?= hr_url('/admin/holidays/import') ?>" enctype="multipart/form-data" class="panel h-100"><?= csrf() ?>
    <h2>Import a list</h2>
    <p class="text-secondary">Excel file with the columns <strong>Date</strong> and <strong>Holiday</strong>. A column <strong>Branch</strong> is optional.</p>
    <input class="form-control mb-3" type="file" name="file" accept=".xlsx,.xls,.csv" required aria-label="Excel file">
    <button class="btn btn-primary">Import</button></form></div>
</div>
<div class="panel mt-3">
  <?php if (!$holidays): ?><p class="empty">No holidays yet.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Date</th><th>Day</th><th>Holiday</th><th>Branch</th><th></th></tr></thead>
    <?php foreach ($holidays as $holiday): ?>
    <tr><td class="text-nowrap"><?= show_date($holiday['day']) ?></td><td><?= e((new DateTimeImmutable($holiday['day']))->format('l')) ?></td><td><?= e($holiday['name']) ?></td>
      <td><?= e($holiday['branch'] === '' ? 'All' : Branches::label($holiday['branch'])) ?></td>
      <td class="text-end"><form method="post" action="<?= hr_url("/admin/holidays/{$holiday['id']}/delete") ?>" data-confirm="Remove this holiday?"><?= csrf() ?><button class="btn btn-sm btn-outline-danger">Remove</button></form></td></tr>
    <?php endforeach ?></table></div>
  <?php endif ?>
</div>
