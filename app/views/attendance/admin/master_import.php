<?php
use Attendance\Month;
use Attendance\Services\MasterData;
use Portal\Request;
$headings = array_column(MasterData::COLUMNS, 'label');
?>
<div class="page-head"><h1>Import master data</h1><a class="btn btn-outline-primary" href="<?= hr_url('/admin/master') ?>">Back to the master data</a></div>
<?php if ($result): ?>
<div class="alert alert-success"><strong>The file was imported.</strong> <?= count($result['added']) ?> employee(s) added, <?= count($result['changed']) ?> changed, <?= $result['same'] ?> without a change.
  <?php if ($result['added']): ?><div class="mt-1">Added: <?= e(implode(', ', $result['added'])) ?>. Their biometric ID is still missing: enter it on their page, so their punches count.</div><?php endif ?></div>
<?php if ($result['problems']): ?>
<div class="panel">
  <h2>Please check <?= count($result['problems']) ?> value(s)</h2>
  <p class="text-secondary">Everything else was saved. Correct these cells in Excel and import the file again, or enter them on the page of the employee.</p>
  <div class="table-responsive"><table class="table mb-0"><thead><tr><th class="num">Row</th><th>Employee</th><th>Column</th><th>What is wrong</th></tr></thead>
    <?php foreach ($result['problems'] as $problem): ?><tr><td class="num"><?= $problem['line'] ?></td><td><?= e($problem['name']) ?></td><td><?= e($problem['column']) ?></td><td><?= e($problem['message']) ?></td></tr><?php endforeach ?>
  </table></div></div>
<?php endif ?>
<?php endif ?>
<form method="post" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <ol>
    <li>Use your own master data sheet, or <a href="<?= hr_url('/admin/master/export') ?>">download the Excel with all employees</a> and fill in what is missing.</li>
    <li>Choose the file here. Known employees are changed, and new ones are added. Empty cells change nothing.</li>
    <li>If it is not clear whom a row belongs to, nothing is imported and you see what to correct.</li>
  </ol>
  <div class="row g-3 align-items-end">
    <div class="col-md-5"><label class="form-label required" for="file">Excel file</label><input class="form-control" type="file" id="file" name="file" accept=".xlsx,.xls,.csv" required></div>
    <?= field('month', 'Changed salaries count from', Request::form('month', Month::current()), ['type' => 'month', 'required' => true]) ?>
    <div class="col-md-3"><button class="btn btn-primary w-100">Import</button></div>
    <div class="col-12">
      <div class="form-check"><input class="form-check-input" type="checkbox" id="add_departments" name="add_departments"<?= checked(Request::method() !== 'POST' || Request::has('add_departments')) ?>>
        <label class="form-check-label" for="add_departments">Add new departments that are in the file</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" id="take_codes" name="take_codes"<?= checked(Request::has('take_codes')) ?>>
        <label class="form-check-label" for="take_codes">Take the employee IDs from the file: employees are found by their name and get the ID of the file, also for the login</label></div>
    </div>
  </div>
  <p class="form-text mt-3 mb-0">Columns: <?= e(implode(', ', $headings)) ?>. A PIN belongs to the address on its left. UNIT is one of <?= e(implode(', ', Attendance\Branches::ALL)) ?>. DOL is the last working day.</p>
</form>
