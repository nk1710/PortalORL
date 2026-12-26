<div class="page-head"><h1>Departments and shifts</h1></div>
<div class="panel">
  <h2>Departments</h2>
  <form method="post" action="<?= hr_url('/admin/shifts/department') ?>" class="d-flex flex-wrap gap-2 mb-3"><?= csrf() ?>
    <input class="form-control new-department" name="name" maxlength="50" required placeholder="Name of a new department" aria-label="Name of a new department"><button class="btn btn-primary">Add department</button></form>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Name</th><th class="num">Employees</th><th class="num">Shifts</th><th></th></tr></thead>
    <?php foreach ($list as $department): $form = "department-{$department['id']}"; ?>
    <tr><td><input class="form-control form-control-sm new-department" name="name" form="<?= $form ?>" value="<?= e($department['name']) ?>" maxlength="50" required aria-label="Name"></td>
      <td class="num"><?= $department['working'] ?: '–' ?></td><td class="num"><?= $department['shifts'] ?: '–' ?></td>
      <td class="text-end"><div class="d-flex gap-2 justify-content-end"><form method="post" id="<?= $form ?>" action="<?= hr_url("/admin/shifts/department/{$department['id']}") ?>"><?= csrf() ?><button class="btn btn-sm btn-outline-primary">Rename</button></form>
        <?php if (!$department['employees']): ?><form method="post" action="<?= hr_url("/admin/shifts/department/{$department['id']}") ?>" data-confirm="<?= e("Delete the department {$department['name']}" . ($department['shifts'] ? ' and its shifts?' : '?')) ?>"><?= csrf() ?><input type="hidden" name="action" value="delete"><button class="btn btn-sm btn-outline-danger">Delete</button></form><?php endif ?></div></td></tr>
    <?php endforeach ?>
  </table></div>
  <p class="form-text mb-0">A department without shifts needs none: a full day has 8 hours there.</p>
</div>
<div class="panel">
  <h2>Shifts</h2>
  <p class="text-secondary">A shift that ends before it starts ends on the next day, for example 20:00 to 08:00. The whole night counts for the day on which it starts.</p>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Department</th><th>Shift</th><th>Start</th><th>End</th><th>In use</th><th></th></tr></thead>
    <?php $last = ''; foreach ($shifts as $shift): $form = "shift-{$shift['id']}"; ?>
    <tr><td><?= $shift['department'] !== $last ? '<strong>' . e($shift['department']) . '</strong>' : '' ?></td>
      <td><input class="form-control form-control-sm shift-name" name="name" form="<?= $form ?>" value="<?= e($shift['name']) ?>" maxlength="30" required aria-label="Name"></td>
      <td><input class="form-control form-control-sm" type="time" name="starts_at" form="<?= $form ?>" value="<?= e($shift['starts_at']) ?>" required aria-label="Start"></td>
      <td><input class="form-control form-control-sm" type="time" name="ends_at" form="<?= $form ?>" value="<?= e($shift['ends_at']) ?>" required aria-label="End"></td>
      <td><input class="form-check-input" type="checkbox" name="active" form="<?= $form ?>"<?= checked((bool) $shift['active']) ?> aria-label="In use"></td>
      <td class="text-end"><form method="post" id="<?= $form ?>" action="<?= hr_url("/admin/shifts/{$shift['id']}") ?>"><?= csrf() ?><button class="btn btn-sm btn-outline-primary">Save</button></form></td></tr>
    <?php $last = $shift['department']; endforeach ?>
  </table></div>
</div>
<form method="post" action="<?= hr_url('/admin/shifts/new') ?>" class="panel"><?= csrf() ?>
  <h2>Add a shift</h2>
  <div class="row g-3 align-items-end">
    <?= choice('department_id', 'Department', $departments, '', 'col-md-4') ?>
    <?= field('name', 'Shift', '', ['required' => true, 'maxlength' => 30, 'width' => 'col-md-3']) ?>
    <?= field('starts_at', 'Start', '', ['type' => 'time', 'required' => true, 'width' => 'col-6 col-md-2']) ?>
    <?= field('ends_at', 'End', '', ['type' => 'time', 'required' => true, 'width' => 'col-6 col-md-2']) ?>
    <div class="col-md-1"><button class="btn btn-primary">Add</button></div>
  </div></form>
