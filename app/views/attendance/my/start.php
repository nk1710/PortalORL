<?php use Portal\Request; ?>
<div class="page-head"><h1>Complete your login</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p>Your mobile number is missing. Please enter it<?= $needsPassword ? ' and choose your own password' : '' ?>. You do this only once. Afterwards you log in with your mobile number and your password.</p>
  <div class="row g-3">
    <?= field('phone', 'Your mobile number', Request::form('phone'), ['type' => 'tel', 'required' => true, 'inputmode' => 'tel', 'maxlength' => 16, 'autocomplete' => 'tel', 'autofocus' => true, 'help' => '10 digits']) ?>
    <?php if ($needsPassword): ?>
    <?= field('password', 'New password', '', ['type' => 'password', 'required' => true, 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password', 'help' => 'At least 8 characters. Nobody else can see it, not even the admin.']) ?>
    <?= field('password_repeat', 'Repeat new password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'data-match' => 'password']) ?>
    <?php endif ?>
    <div class="col-12"><button class="btn btn-primary">Save and go on</button></div>
  </div>
</form>
