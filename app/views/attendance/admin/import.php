<?php use Attendance\Month; ?>
<div class="page-head"><h1>Import punches</h1></div>
<?php foreach ($salaries as $row): ?>
<div class="panel d-flex flex-wrap align-items-center gap-3">
  <div class="flex-grow-1"><strong>The salary of <?= e(Month::name($row['month'])) ?> is ready:</strong> <?= $row['employees'] ?> employee(s) with attendance, <?= money($row['net']) ?> altogether. You can check and change it.</div>
  <a class="btn btn-primary" href="<?= hr_url("/admin/salary/{$row['month']}") ?>">Open the salary</a></div>
<?php endforeach ?>
<form method="post" action="<?= hr_url('/admin/import') ?>" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <p>Export the attendance report of the biometric machine as Excel and choose it here. The salary of everybody in it is made at once. You can import the same days again: punches that are already there are not added twice.</p>
  <div class="row g-3 align-items-end">
    <div class="col-md-5"><label class="form-label required" for="file">Excel or CSV file</label><input class="form-control" type="file" id="file" name="file" accept=".xlsx,.xls,.csv" required></div>
    <?= choice('date_order', 'Dates written as text', ['day' => 'Day first (31/12/2026)', 'month' => 'Month first (12/31/2026)'], 'day', 'col-md-4') ?>
    <div class="col-md-3"><button class="btn btn-primary w-100">Import</button></div>
  </div>
  <p class="form-text mt-3 mb-0">Every row needs the ID of the employee and a date, and one of these: the time of one punch, an in time and an out time, or a list of all punches. The report of a whole month with one column per day (1 to 31) can be imported too, if its period is written above the table.</p>
</form>
<div class="panel">
  <h2>Last imports</h2>
  <?php if (!$imports): ?><p class="empty">Nothing is imported yet.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Imported</th><th>File</th><th class="num">Punches</th><th>From</th><th>To</th><th>By</th><th></th></tr></thead>
    <?php foreach ($imports as $import): ?>
    <tr><td class="text-nowrap"><?= show_datetime($import['created_at']) ?></td><td><?= e($import['file_name']) ?></td><td class="num"><?= $import['punches'] ?></td>
      <td class="text-nowrap"><?= show_date($import['first']) ?></td><td class="text-nowrap"><?= show_date($import['last']) ?></td><td><?= e($import['username']) ?></td>
      <td class="text-end"><form method="post" action="<?= hr_url("/admin/import/{$import['id']}/undo") ?>" data-confirm="Remove all punches that this file has added?"><?= csrf() ?>
        <button class="btn btn-sm btn-outline-danger">Undo</button></form></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
