<?php
use MedCare\Services\CashBook;
use MedCare\Services\Payments;
use Portal\Request;

$category = Request::form('category');
$mode = Request::form('payment_mode');
?>
<div class="page-head"><h1>Expenses</h1><a href="<?= url('/reports/expenses') ?>">Report</a></div>
<form method="post" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <h2>Add an expense</h2>
  <div class="row g-3">
    <?= field('entry_date', 'Date', Request::form('entry_date', $today), ['type' => 'date', 'required' => true, 'width' => 'col-md-3', 'max' => $today]) ?>
    <?= field('amount', 'Amount (₹)', Request::form('amount'), ['type' => 'number', 'required' => true, 'width' => 'col-md-3', 'min' => '0.01', 'step' => '0.01']) ?>
    <div class="col-md-3"><label class="form-label" for="payment_mode">Paid by</label>
      <select class="form-select" id="payment_mode" name="payment_mode"><?php foreach (Payments::MODES as $item): ?><option<?= selected($item === $mode) ?>><?= e($item) ?></option><?php endforeach ?></select></div>
    <div class="col-md-3"><label class="form-label" for="category">Category</label>
      <select class="form-select" id="category" name="category"><?php foreach (CashBook::CATEGORIES as $item): ?><option<?= selected($item === $category) ?>><?= e($item) ?></option><?php endforeach ?></select></div>
    <?= field('description', 'What was bought', Request::form('description'), ['required' => true, 'width' => 'col-md-6', 'maxlength' => 200]) ?>
    <?= field('paid_to', 'Paid to (optional)', Request::form('paid_to'), ['width' => 'col-md-6', 'maxlength' => 100]) ?>
    <?= field('proof', 'Bill or photo (optional)', '', ['type' => 'file', 'width' => 'col-md-6', 'accept' => 'image/jpeg,image/png,image/webp,application/pdf', 'help' => 'Photo or PDF, up to 8 MB']) ?>
    <div class="col-12"><button class="btn btn-primary">Save expense</button></div>
  </div>
</form>
<?= view('medcare/cash/list', ['page' => $page, 'address' => '/expenses', 'columns' => ['category' => 'Category',
    'description' => 'What was bought', 'paid_to' => 'Paid to', 'payment_mode' => 'Paid by'], 'empty' => 'No expenses yet.']) ?>
