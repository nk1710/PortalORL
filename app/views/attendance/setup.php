<?php use Portal\Request; ?>
<div class="panel">
  <h1 class="mb-1">Set up attendance &amp; salary</h1>
  <p class="text-secondary">This is done once. The admin of the pharmacy (MedCare) confirms it.</p>
  <form method="post" class="row g-3">
    <?= csrf() ?>
    <div class="col-12"><h2 class="mb-0">1. MedCare admin</h2></div>
    <?= field('owner_username', 'MedCare username', Request::form('owner_username'), ['required' => true, 'width' => 'col-12', 'autocomplete' => 'off', 'autocapitalize' => 'none']) ?>
    <?= field('owner_password', 'MedCare password', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'autocomplete' => 'off']) ?>
    <?= field('owner_pin', 'MedCare admin PIN', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'inputmode' => 'numeric', 'autocomplete' => 'off']) ?>
    <div class="col-12"><h2 class="mb-0 mt-2">2. New admin for attendance &amp; salary</h2>
      <div class="form-text">This account sees all salaries. It is separate, so pharmacy admins cannot open this part.</div></div>
    <?= field('username', 'Username', Request::form('username'), ['required' => true, 'width' => 'col-12',
        'pattern' => '[A-Za-z0-9._\-]{3,32}', 'title' => '3 to 32 letters, digits, dots, dashes or underscores', 'autocomplete' => 'username', 'autocapitalize' => 'none']) ?>
    <?= field('password', 'Password', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password']) ?>
    <?= field('password_repeat', 'Repeat password', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'autocomplete' => 'new-password', 'data-match' => 'password']) ?>
    <div class="col-12"><button class="btn btn-primary w-100">Finish setup</button></div>
  </form>
</div>
