<?php
use MedCare\Units;
use Portal\Request;

$price = static fn (string $name, string $label): string => field($name, $label,
    Request::form($name, Units::rupees($batch[$name])), ['type' => 'number', 'min' => '0.01', 'step' => '0.01']);
?>
<div class="page-head"><h1>Batch prices</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p><?= e($batch['product_name']) ?>, batch <?= e($batch['batch_no']) ?>. Leave MRP and selling price empty to use the prices of the medicine.</p>
  <div class="row g-3">
    <?= $price('mrp', 'MRP (₹, incl. GST)') ?>
    <?= $price('selling_price', 'Selling price (₹, incl. GST)') ?>
    <?= $price('purchase_price', 'Purchase price (₹, incl. GST)') ?>
    <div class="col-12"><?= pin_fields() ?></div>
    <div class="col-12"><button class="btn btn-primary">Save prices</button>
      <a class="btn btn-outline-secondary" href="<?= url("/medicines/{$batch['product_id']}") ?>">Cancel</a></div>
  </div>
</form>
