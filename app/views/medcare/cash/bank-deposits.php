<?php use Portal\Request; ?>
<div class="page-head"><h1>Bank deposits</h1><a href="<?= url('/reports/bank-deposits') ?>">Report</a></div>
<form method="post" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <h2>Cash put in the bank</h2>
  <div class="row g-3">
    <?= field('entry_date', 'Date', Request::form('entry_date', $today), ['type' => 'date', 'required' => true, 'width' => 'col-md-3', 'max' => $today]) ?>
    <?= field('amount', 'Amount (₹)', Request::form('amount'), ['type' => 'number', 'required' => true, 'width' => 'col-md-3', 'min' => '0.01', 'step' => '0.01']) ?>
    <?= field('bank', 'Bank (optional)', Request::form('bank'), ['width' => 'col-md-6', 'maxlength' => 100]) ?>
    <?= field('reference', 'Slip number or note (optional)', Request::form('reference'), ['width' => 'col-md-6', 'maxlength' => 200]) ?>
    <?= field('proof', 'Slip or proof (optional)', '', ['type' => 'file', 'width' => 'col-md-6', 'accept' => 'image/jpeg,image/png,image/webp,application/pdf', 'help' => 'Photo or PDF, up to 8 MB']) ?>
    <div class="col-12"><button class="btn btn-primary">Save deposit</button></div>
  </div>
</form>
<?= view('medcare/cash/list', ['page' => $page, 'address' => '/bank-deposits', 'columns' => ['bank' => 'Bank',
    'reference' => 'Slip number or note'], 'empty' => 'No deposits yet.']) ?>
