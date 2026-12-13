<?php use Portal\Request; ?>
<div class="page-head"><h1>Correct stock</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p><?= e($batch['product_name']) ?>, batch <?= e($batch['batch_no']) ?>, expiry <?= show_date($batch['expiry_date']) ?: 'not known' ?>.
    Current stock: <strong><?= $batch['quantity_on_hand'] ?></strong></p>
  <div class="row g-3">
    <?= field('quantity', 'Counted quantity', Request::form('quantity'), ['type' => 'number', 'required' => true, 'min' => 0, 'step' => 1]) ?>
    <div class="col-12"><?= pin_fields() ?></div>
    <div class="col-12"><button class="btn btn-primary">Save correction</button>
      <a class="btn btn-outline-secondary" href="<?= url("/medicines/{$batch['product_id']}") ?>">Cancel</a></div>
  </div>
</form>
