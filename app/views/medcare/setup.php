<?php
use MedCare\Branches;
use Portal\Request;
?>
<div class="panel">
  <h1 class="mb-1">Welcome · <?= e(Branches::label()) ?></h1>
  <p class="text-secondary">Create the shared admin account and admin PIN (used across Palwal and Jasola).</p>
  <form method="post" class="row g-3">
    <?= csrf() ?>
    <?php if ($needs_key): ?>
    <?= field('setup_key', 'Setup key', Request::form('setup_key'), ['required' => true, 'width' => 'col-12', 'autocomplete' => 'off',
        'help' => "Open the file $key_file in the File Manager of your hosting and copy its text."]) ?>
    <?php endif ?>
    <?= field('store_name', 'Store name', Request::form('store_name', $default_store_name ?? $store['store_name']), ['required' => true, 'width' => 'col-12', 'maxlength' => 200]) ?>
    <?= field('username', 'Admin username', Request::form('username'), ['required' => true, 'width' => 'col-12',
        'pattern' => '[A-Za-z0-9._\-]{3,32}', 'title' => '3 to 32 letters, digits, dots, dashes or underscores', 'autocomplete' => 'username', 'autocapitalize' => 'none']) ?>
    <?= field('password', 'Password', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'minlength' => 8, 'maxlength' => 72, 'autocomplete' => 'new-password']) ?>
    <?= field('password_repeat', 'Repeat password', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'autocomplete' => 'new-password', 'data-match' => 'password']) ?>
    <?= field('pin', 'Admin PIN', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'inputmode' => 'numeric', 'pattern' => '[0-9]{4,8}', 'title' => '4 to 8 digits', 'autocomplete' => 'off']) ?>
    <?= field('pin_repeat', 'Repeat PIN', '', ['type' => 'password', 'required' => true, 'width' => 'col-6', 'inputmode' => 'numeric', 'autocomplete' => 'off', 'data-match' => 'pin']) ?>
    <div class="col-12 form-text">The PIN has 4 to 8 digits and protects price and stock changes. Keep it
      different from the password, and store it safely: it cannot be recovered.</div>
    <div class="col-12"><button class="btn btn-primary w-100">Finish setup</button></div>
  </form>
</div>
