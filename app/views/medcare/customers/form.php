<?php use Portal\Request; ?>
<div class="page-head"><h1>Add customer</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <?php if ($similar): ?><input type="hidden" name="confirmed" value="1"><?php endif ?>
  <div class="row g-3">
    <?= field('name', 'Name', Request::form('name'), ['required' => true, 'maxlength' => 100]) ?>
    <?= field('phone', 'Phone (optional)', Request::form('phone'), ['type' => 'tel', 'maxlength' => 20, 'pattern' => '[0-9 +\-]{10,20}', 'title' => '10 digit phone number']) ?>
    <?= field('address', 'Address (optional)', Request::form('address'), ['maxlength' => 300]) ?>
    <div class="col-12"><button class="btn btn-primary"><?= $similar ? 'Save anyway' : 'Save' ?></button>
      <a class="btn btn-outline-secondary" href="<?= url('/customers') ?>">Cancel</a></div>
  </div>
</form>
