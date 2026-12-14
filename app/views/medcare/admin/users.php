<?php
use MedCare\Branches;
use MedCare\Services\Users;
?>
<div class="page-head"><h1>Users · <?= e(Branches::label()) ?></h1></div>
<div class="panel">
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Username</th><th>Role</th><th>Active</th><th>New password</th><th></th></tr></thead>
    <?php foreach ($users as $user): $form = "user-{$user['id']}"; ?>
    <tr>
      <td><?= e($user['username']) ?></td>
      <td><select class="form-select form-select-sm role-select" name="role" form="<?= $form ?>" aria-label="Role">
        <?php foreach (Users::ROLES as $role): ?><option<?= selected($role === $user['role']) ?>><?= e($role) ?></option><?php endforeach ?></select></td>
      <td><input class="form-check-input" type="checkbox" name="active" form="<?= $form ?>" aria-label="Active"<?= checked((bool) $user['active']) ?>></td>
      <td><input class="form-control form-control-sm password-input" type="password" name="new_password" form="<?= $form ?>" minlength="8" maxlength="72"
        autocomplete="new-password" placeholder="Leave empty to keep" aria-label="New password"></td>
      <td><form method="post" id="<?= $form ?>" action="<?= url("/admin/users/{$user['id']}") ?>"><?= csrf() ?>
        <button class="btn btn-sm btn-outline-primary">Save</button></form></td>
    </tr>
    <?php endforeach ?>
  </table></div>
</div>
<form method="post" class="panel">
  <?= csrf() ?>
  <h2>Add user</h2>
  <p class="text-secondary">STAFF and MANAGER accounts belong only to <?= e(Branches::label()) ?>. ADMIN accounts can log in to every branch.<br>
    STAFF: bills, purchases, expenses, bank deposits, reports, and requests to correct a bill.
    MANAGER: also approves requests, does returns and cancellations without asking, and edits medicines.</p>
  <div class="row g-3 align-items-end">
    <?= field('username', 'Username', '', ['required' => true, 'pattern' => '[A-Za-z0-9._\-]{3,32}', 'title' => '3 to 32 letters, digits, dots, dashes or underscores', 'autocomplete' => 'off', 'autocapitalize' => 'none']) ?>
    <?= field('password', 'Password', '', ['type' => 'password', 'required' => true, 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password']) ?>
    <div class="col-md-2"><label class="form-label" for="role">Role</label>
      <select class="form-select" id="role" name="role"><?php foreach (Users::ROLES as $role): ?><option><?= e($role) ?></option><?php endforeach ?></select></div>
    <div class="col-md-2"><button class="btn btn-primary w-100">Add user</button></div>
  </div>
</form>
