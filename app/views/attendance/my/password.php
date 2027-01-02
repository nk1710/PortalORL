<div class="page-head"><h1>Change password</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <?php if ($isFirst): ?>
  <p>Your password is still your first name, which everybody knows. <?= $canWait
      ? 'You can choose your own password now or later. Until then, your payslips and bank details stay hidden.'
      : 'You decide about the attendance of others, so please choose your own password before you go on.' ?></p>
  <?php endif ?>
  <div class="row g-3">
    <?php if (!$isFirst): ?><?= field('current', 'Current password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?><?php endif ?>
    <?= field('password', 'New password', '', ['type' => 'password', 'required' => true, 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password', 'help' => 'At least 8 characters. Nobody else can see it, not even the admin.']) ?>
    <?= field('password_repeat', 'Repeat new password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'data-match' => 'password']) ?>
    <div class="col-12 d-flex flex-wrap gap-2"><button class="btn btn-primary">Save password</button>
      <?php if ($isFirst && $canWait): ?><a class="btn btn-outline-secondary" href="<?= hr_url('/my') ?>">Not now</a><?php endif ?></div>
  </div>
</form>
