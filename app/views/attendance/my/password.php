<div class="page-head"><h1>Change password</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <?php if ($isFirst): ?><p>Please choose your own password before you go on. Nobody else can see it, not even the admin.</p><?php endif ?>
  <div class="row g-3">
    <?= field('current', 'Current password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
    <?= field('password', 'New password', '', ['type' => 'password', 'required' => true, 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password', 'help' => 'At least 8 characters']) ?>
    <?= field('password_repeat', 'Repeat new password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'data-match' => 'password']) ?>
    <div class="col-12"><button class="btn btn-primary">Save password</button></div>
  </div>
</form>
