<?php
$working = array_filter($employees, static fn (array $row): bool => !$row['has_left']);
$name = static fn (array $row): string => "{$row['name']} ({$row['code']})" . ($row['has_left'] ? ', has left' : '');
$teams = array_count_values(array_filter(array_column($working, 'supervisor_id')));
?>
<div class="page-head"><h1>Supervisors</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p class="text-secondary">A supervisor logs in like every employee and gets the menu <strong>My team</strong>: approve check-ins with the selfie, approve or enter leave, and correct the attendance. Salaries, bank details and documents stay hidden. Supervisors also see the teams of the supervisors below them. Without a supervisor, only the admins decide, and they can always decide for everybody.</p>
  <div class="row g-3 mb-3"><div class="col-md-5"><label class="form-label" for="fill_department">The same supervisor for a department</label>
    <select class="form-select" id="fill_department" aria-label="Department"><option value="">All departments</option>
      <?php foreach (array_unique(array_column($working, 'department')) as $department): ?><option><?= e($department) ?></option><?php endforeach ?></select></div>
    <div class="col-md-5"><label class="form-label" for="fill">Supervisor</label>
    <select class="form-select" id="fill" data-fill-supervisor><option value="">Please choose</option>
      <?php foreach ($working as $row): ?><option value="<?= $row['id'] ?>"><?= e($name($row)) ?></option><?php endforeach ?></select></div>
    <div class="col-md-2 d-flex align-items-end"><button type="button" class="btn btn-outline-primary w-100" data-fill-button>Fill in</button></div></div>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Employee</th><th>Department</th><th>Supervisor</th></tr></thead>
    <?php foreach ($working as $row): ?>
    <tr data-department="<?= e($row['department']) ?>"><td><a href="<?= hr_url("/admin/employees/{$row['id']}") ?>"><?= e($row['name']) ?></a><div class="small text-secondary"><?= e($row['code']) ?>
        <?php if (isset($teams[$row['id']])): ?> · <span class="badge text-bg-info">Team of <?= $teams[$row['id']] ?></span><?php if ($row['password_hash'] === null || !$row['login_active']): ?> <span class="badge text-bg-warning">cannot log in</span><?php endif ?><?php endif ?></div></td>
      <td><?= e($row['department']) ?></td>
      <td><select class="form-select" name="supervisor[<?= $row['id'] ?>]" aria-label="<?= e("Supervisor of {$row['name']}") ?>"><option value="">Only the admins</option>
        <?php foreach ($employees as $other): if ($other['id'] === $row['id'] || ($other['has_left'] && $other['id'] !== $row['supervisor_id'])) { continue; } ?><option value="<?= $other['id'] ?>"<?= selected($other['id'] === $row['supervisor_id']) ?>><?= e($name($other)) ?></option><?php endforeach ?></select></td></tr>
    <?php endforeach ?>
  </table></div>
  <button class="btn btn-primary">Save supervisors</button>
</form>
