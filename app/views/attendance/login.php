<?php use Portal\Request; ?>
<div class="panel">
  <h1 class="mb-1"><?= $isAdmin ? 'Admin log in' : 'Employee log in' ?></h1>
  <p class="text-secondary mb-3">Attendance &amp; salary</p>
  <form method="post" class="row g-3">
    <?= csrf() ?>
    <?= field('username', $isAdmin ? 'Username' : 'Your name or mobile number', Request::form('username'), ['required' => true, 'width' => 'col-12', 'autofocus' => true,
        'autocomplete' => 'username', 'autocapitalize' => 'none']) ?>
    <?= field('password', 'Password', '', ['type' => 'password', 'required' => true, 'width' => 'col-12', 'autocomplete' => 'current-password']) ?>
    <div class="col-12"><button class="btn btn-primary w-100">Log in</button></div>
  </form>
  <?php if (!$isAdmin): ?><p class="form-text mt-3 mb-0">First time here? Your password is your first name in small letters. If others have the same first name, enter your mobile number or your full name. Forgot your password? Ask the admin for a new one.</p><?php endif ?>
</div>
<p class="text-center mb-1"><a href="<?= hr_url($isAdmin ? '/login' : '/admin/login') ?>"><?= $isAdmin ? 'Employee log in' : 'Admin log in' ?></a></p>
