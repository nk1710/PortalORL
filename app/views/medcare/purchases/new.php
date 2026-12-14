<?php
use MedCare\Services\Stock;
use MedCare\Web;
?>
<div class="page-head"><h1>Record purchase</h1></div>
<form id="purchase-form" method="dialog">
  <div class="alert alert-danger" id="errors" role="alert" hidden></div>
  <div class="panel"><div class="row g-3">
    <?= field('supplier', 'Supplier', '', ['required' => true, 'width' => 'col-md-5', 'maxlength' => 200]) ?>
    <?= field('invoice_no', 'Invoice number', '', ['required' => true, 'maxlength' => 50]) ?>
    <?= field('purchase_date', 'Purchase date', $today, ['type' => 'date', 'required' => true, 'width' => 'col-md-3', 'max' => $today]) ?>
  </div></div>
  <div class="panel">
    <div class="position-relative mb-3">
      <label class="form-label" for="search">Add medicine</label>
      <input class="form-control" id="search" type="search" autocomplete="off" placeholder="Type a medicine or company name">
      <div class="list-group search-results" id="results"></div>
    </div>
    <div class="table-responsive"><table class="table align-middle purchase-lines">
      <thead><tr><th>Medicine</th><th>Batch no.</th><th>Expiry</th><th>Quantity</th><th>Purchase price (₹)</th><th class="num">Amount</th><th></th></tr></thead>
      <tbody id="lines" data-max-batch="<?= Stock::MAX_BATCH_NO_LENGTH ?>" data-today="<?= e($today) ?>"></tbody>
    </table></div>
    <p class="empty" id="no-lines">Search for a medicine above to add it. A new medicine must be <a href="<?= url('/medicines/new') ?>" target="_blank">added to the list</a> first.</p>
    <div class="text-end fs-5">Total: <strong id="total">₹0.00</strong></div>
  </div>
  <div class="panel">
    <div class="form-check mb-3"<?= Web::isAdmin() ? '' : ' hidden' ?>><input class="form-check-input" type="checkbox" id="update_prices">
      <label class="form-check-label" for="update_prices">Also set these as the current purchase prices of the medicines (needs the admin PIN)</label></div>
    <?= pin_fields(true) ?>
    <button class="btn btn-primary mt-3" id="save">Save purchase</button>
  </div>
</form>
<script src="<?= asset('js/picker.js') ?>" defer></script>
<script src="<?= asset('js/purchase.js') ?>" defer data-search="<?= url('/medicines/search') ?>" data-save="<?= url('/purchases/new') ?>"></script>
