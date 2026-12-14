<?php
use MedCare\Branches;
use Portal\Request;
?>
<div class="panel">
  <h1 class="mb-1">MedCare log in</h1>
  <p class="text-secondary mb-3"><?= e(Branches::company() . ' · ' . Branches::label()) ?></p>
  <form method="post" class="row g-3">
    <?= csrf() ?>
    <?= field('username', 'Username', Request::form('username'), ['required' => true, 'width' => 'col-12', 'autofocus' => true,
        'autocomplete' => 'username', 'autocapitalize' => 'none']) ?>
    <?= field('password', 'Password', '', ['type' => 'password', 'required' => true, 'width' => 'col-12', 'autocomplete' => 'current-password']) ?>
    <div class="col-12"><button class="btn btn-primary w-100">Log in</button></div>
  </form>
</div>
