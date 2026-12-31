<?php
use Attendance\Branches;
use Attendance\Services\Employees;
use MedCare\Clock;
?>
<div class="page-head"><h1>Employees</h1><div class="d-flex gap-2 flex-wrap">
  <?php if ($withoutLogin): ?><form method="post" action="<?= hr_url('/admin/employees/logins') ?>" data-confirm="Create a login for <?= $withoutLogin ?> employee(s)? The first passwords are downloaded once as an Excel file."><?= csrf() ?><button class="btn btn-outline-primary">Create <?= $withoutLogin ?> login(s)</button></form><?php endif ?>
  <a class="btn btn-outline-primary" href="<?= hr_url('/admin/employees/import') ?>">Import list</a>
  <a class="btn btn-primary" href="<?= hr_url('/admin/employees/new') ?>">New employee</a></div></div>
<form method="get" class="filters">
  <input class="form-control" type="search" name="q" value="<?= e($text) ?>" placeholder="Name, employee ID or biometric ID" aria-label="Search">
  <select class="form-select" name="branch" data-submit aria-label="Branch"><option value="">All branches</option>
    <?php foreach (Branches::ALL as $slug => $label): ?><option value="<?= e($slug) ?>"<?= selected($slug === $branch) ?>><?= e($label) ?></option><?php endforeach ?></select>
  <select class="form-select" name="department" data-submit aria-label="Department"><option value="">All departments</option>
    <?php foreach ($departments as $id => $label): ?><option value="<?= $id ?>"<?= selected($id === $department) ?>><?= e($label) ?></option><?php endforeach ?></select>
  <select class="form-select" name="status" data-submit aria-label="Status"><?php foreach (['active' => 'Working', 'left' => 'Left', 'all' => 'All'] as $key => $label): ?><option value="<?= $key ?>"<?= selected($key === $status) ?>><?= $label ?></option><?php endforeach ?></select>
  <button class="btn btn-outline-primary">Search</button>
</form>
<div class="panel">
  <?php if (!$page->items): ?><p class="empty">No employees found.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>ID</th><th>Name</th><th>Department</th><th>Branch</th><th>Biometric ID</th><th>Joined</th><th class="num">Monthly gross</th><th>Login</th><th></th></tr></thead>
    <?php foreach ($page->items as $employee): ?>
    <tr><td><?= e($employee['code']) ?></td><td><a href="<?= hr_url("/admin/employees/{$employee['id']}") ?>"><?= e($employee['name']) ?></a>
        <?php if ($employee['designation'] !== ''): ?><div class="small text-secondary"><?= e($employee['designation']) ?></div><?php endif ?>
        <?php if ($employee['employment'] === 'PART'): ?><span class="badge text-bg-info"><?= e(Employees::employmentLabel($employee)) ?></span><?php endif ?></td>
      <td><?= e($employee['department']) ?></td><td><?= e(Branches::label($employee['branch'])) ?></td><td><?= $employee['device_code'] !== '' ? e($employee['device_code']) : '<span class="badge text-bg-warning">missing</span>' ?></td>
      <td class="text-nowrap"><?= show_date($employee['joined_on']) ?><?php if ($employee['left_on'] !== null): ?><div class="small text-danger">until <?= e(Clock::displayDate($employee['left_on'])) ?></div><?php endif ?></td>
      <td class="num"><?= money_or_dash($employee['gross']) ?></td><td><?= $employee['password_hash'] === null ? 'None' : ($employee['login_active'] ? 'Yes' : 'Blocked') ?></td>
      <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?= hr_url("/admin/master/{$employee['id']}") ?>">Profile</a>
        <a class="btn btn-sm btn-outline-primary" href="<?= hr_url("/admin/attendance/{$employee['id']}") ?>">Attendance</a></td></tr>
    <?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php endif ?>
</div>
