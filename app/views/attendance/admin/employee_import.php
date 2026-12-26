<?php use Attendance\Month; ?>
<div class="page-head"><h1>Import staff list</h1></div>
<form method="post" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <ol>
    <li><a href="<?= hr_url('/admin/employees/sample') ?>">Download the sample file</a> and fill in one row per employee.</li>
    <li>Name, department, joining date and monthly gross are needed. Everything else can stay empty.</li>
    <li>Choose the file here. If a row has a mistake, nothing is imported and you see what to correct.</li>
  </ol>
  <div class="row g-3 align-items-end">
    <div class="col-md-6"><label class="form-label required" for="file">Excel file</label><input class="form-control" type="file" id="file" name="file" accept=".xlsx,.xls,.csv" required></div>
    <div class="col-md-3"><button class="btn btn-primary w-100">Import</button></div>
  </div>
  <p class="form-text mt-3 mb-0">An empty employee ID gets the next free number. The branch can stay empty, or be <?= e(implode(', ', Attendance\Branches::ALL)) ?>. Without a week off, the day from the settings is used.</p>
</form>
<form method="post" action="<?= hr_url('/admin/employees/leave') ?>" enctype="multipart/form-data" class="panel mt-3">
  <?= csrf() ?>
  <h2>Leave balances</h2>
  <p>For employees who are already in the list. The Excel file needs the columns <strong>Employee ID</strong> and <strong>Leave balance</strong>, such as 7.5. If a row has a mistake, nothing is imported.</p>
  <div class="row g-3 align-items-end">
    <div class="col-md-5"><label class="form-label required" for="leavefile">Excel file</label><input class="form-control" type="file" id="leavefile" name="file" accept=".xlsx,.xls,.csv" required></div>
    <?= field('month', 'Balance of the month', Month::add(Month::current(), -1), ['type' => 'month', 'required' => true, 'width' => 'col-md-4']) ?>
    <div class="col-md-3"><button class="btn btn-primary w-100">Import balances</button></div>
  </div>
  <p class="form-text mt-3 mb-0">The balance includes the leave added in this month. Leave taken in this month is not subtracted yet: enter it under Requests. An older balance is replaced.</p>
</form>
