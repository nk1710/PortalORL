<div class="page-head"><h1>Admins</h1></div>
<div class="panel">
  <p class="text-secondary">Every admin has all rights: change salaries, days, attendance and leave, add employees and departments, upload documents, and change the settings. Add a login of its own for HR below. The audit log shows who has changed what. Give these logins only to people who need them.</p>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Username</th><th>Active</th><th>New password</th><th></th></tr></thead>
    <?php foreach ($admins as $admin): $form = "admin-{$admin['id']}"; ?>
    <tr><td><?= e($admin['username']) ?></td>
      <td><input class="form-check-input" type="checkbox" name="active" form="<?= $form ?>" aria-label="Active"<?= checked((bool) $admin['active']) ?>></td>
      <td><input class="form-control form-control-sm password-input" type="password" name="new_password" form="<?= $form ?>" minlength="8" maxlength="72" autocomplete="new-password" placeholder="Leave empty to keep" aria-label="New password"></td>
      <td><form method="post" id="<?= $form ?>" action="<?= hr_url("/admin/admins/{$admin['id']}") ?>"><?= csrf() ?><button class="btn btn-sm btn-outline-primary">Save</button></form></td></tr>
    <?php endforeach ?>
  </table></div>
</div>
<form method="post" class="panel"><?= csrf() ?>
  <h2>Add admin</h2>
  <div class="row g-3 align-items-end">
    <?= field('username', 'Username', '', ['required' => true, 'width' => 'col-md-3', 'pattern' => '[A-Za-z0-9._\-]{3,32}', 'title' => '3 to 32 letters, digits, dots, dashes or underscores', 'autocomplete' => 'off', 'autocapitalize' => 'none']) ?>
    <?= field('password', 'Password', '', ['type' => 'password', 'required' => true, 'width' => 'col-md-3', 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password']) ?>
    <?= field('password_repeat', 'Repeat password', '', ['type' => 'password', 'required' => true, 'width' => 'col-md-3', 'autocomplete' => 'new-password', 'data-match' => 'password']) ?>
    <div class="col-md-3"><button class="btn btn-primary w-100">Add admin</button></div>
  </div></form>
