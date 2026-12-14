<?php
use MedCare\Branches;
use MedCare\Services\BillDocument;
use MedCare\Services\Billing;
use MedCare\Services\BillLink;
use MedCare\Services\BillRequests;
use MedCare\Services\Payments;

$brand = Branches::brand();
$hasDiscount = (bool) $bill['discount'];
$isCredit = $bill['payment_mode'] === Billing::CREDIT;
?>
<div class="page-head no-print">
  <h1>Bill <?= e($bill['bill_no']) ?></h1>
  <div class="d-flex gap-2 flex-wrap">
    <?php if (!$bill['cancelled_at'] && !$request): ?>
    <a class="btn btn-outline-primary" href="<?= url("/billing/{$bill['id']}/return") ?>">Return items</a>
    <a class="btn btn-outline-primary" href="<?= url("/billing/{$bill['id']}/correct") ?>">Correct bill</a>
    <?php endif ?>
    <a class="btn btn-outline-primary" href="<?= url('/billing/new') ?>">New bill</a>
    <a class="btn btn-outline-primary" href="<?= url("/billing/{$bill['id']}/download", ['format' => 'word']) ?>">Download Word</a>
    <a class="btn btn-primary" href="<?= url("/billing/{$bill['id']}/download", ['format' => 'pdf']) ?>">Download PDF</a>
    <button class="btn btn-outline-secondary" type="button" data-print>Print slip</button>
  </div>
</div>
<?php if ($bill['cancelled_at']): ?>
<div class="alert alert-danger no-print d-flex justify-content-between align-items-center gap-3 flex-wrap">
  <span>This bill was cancelled on <?= show_datetime($bill['cancelled_at']) ?>.</span>
  <a class="btn btn-sm btn-danger" href="<?= url('/billing/new', ['copy' => $bill['id']]) ?>">Make the corrected bill</a>
</div>
<?php elseif ($request): ?>
<div class="alert alert-warning no-print"><?= e($request['username']) ?> asked: <strong><?= e(BillRequests::KINDS[$request['kind']]) ?></strong>.
  A manager or admin has to decide. <a href="<?= url('/requests') ?>">Show requests</a></div>
<?php endif ?>
<?php if ($message): ?>
<form class="panel no-print whatsapp" data-whatsapp="<?= e($message) ?>">
  <label class="form-label mb-0" for="whatsapp">WhatsApp number of the customer</label>
  <input class="form-control" id="whatsapp" type="tel" inputmode="tel" maxlength="20" value="<?= e($bill['customer_phone']) ?>" placeholder="10 digits" pattern="[0-9 +\-]{10,20}" title="10 digit phone number" required>
  <button class="btn btn-success">Send on WhatsApp</button>
  <span class="small text-secondary">Sends a link to the PDF. It works for <?= BillLink::DAYS ?> days.</span>
</form>
<?php endif ?>
<div class="panel slip">
  <img class="slip-art" src="<?= asset("img/$brand/header.jpg") ?>" alt="<?= e(Branches::company()) ?>">
  <div class="slip-body">
  <div class="slip-date"><?= show_datetime($bill['bill_date']) ?></div>
  <h2 class="slip-title">TAX INVOICE<?= $returned['status'] ? ' - ' . e($returned['status']) : '' ?></h2>
  <div class="slip-head">
    <div>
      <div>Customer: <strong><?= e($bill['customer_name'] ?: 'Walk-in') ?></strong></div>
      <?php if ($bill['customer_phone']): ?><div>Phone: <?= e($bill['customer_phone']) ?></div><?php endif ?>
      <?php if ($bill['bill_type']): ?><div><?= e($bill['bill_type'] . ($bill['patient_no'] ? ": {$bill['patient_no']}" : '')) ?></div><?php endif ?>
      <?php if ($bill['doctor_name']): ?><div>Doctor: <?= e($bill['doctor_name']) ?></div><?php endif ?>
      <?php if ($bill['prescription_ref']): ?><div>Prescription: <?= e($bill['prescription_ref']) ?></div><?php endif ?>
    </div>
    <div class="slip-details">
      <div>Bill no.: <strong><?= e($bill['bill_no']) ?></strong></div>
      <div>Branch: <?= e(Branches::label()) ?></div>
      <div>Billed by: <?= e($bill['username']) ?><?= $bill['role'] === 'ADMIN' ? ' (Admin)' : '' ?></div>
      <div>GSTIN: <?= e($store['gst_number'] ?: '____________________') ?></div>
    </div>
  </div>
  <div class="table-responsive"><table class="table table-sm">
    <thead><tr><th>Medicine</th><th>HSN</th><th>Batch</th><th>Expiry</th><th class="num">Qty</th><th class="num">MRP</th><th class="num">Rate</th>
      <th class="num">GST</th><th class="num"><?= $hasDiscount ? 'Price' : 'Amount' ?></th>
      <?php if ($hasDiscount): ?><th class="num">Discount</th><th class="num">After discount</th><?php endif ?></tr></thead>
    <?php foreach ($items as $item): ?><tr><td><?= e($item['label']) ?></td><td><?= e($item['hsn_code']) ?></td><td><?= e($item['batch_no']) ?></td><td class="text-nowrap"><?= show_date($item['expiry_date']) ?></td>
      <td class="num"><?= $item['quantity'] ?></td><td class="num"><?= rupees($item['shown_mrp']) ?></td><td class="num"><?= rupees($item['shown_rate']) ?></td>
      <td class="num"><?= rate($item['gst_rate']) ?>%</td><td class="num"><?= rupees($item['gross']) ?></td>
      <?php if ($hasDiscount): ?><td class="num">-<?= rupees($item['discount']) ?></td><td class="num"><?= rupees($item['amount']) ?></td><?php endif ?></tr><?php endforeach ?>
  </table></div>
  <div class="slip-totals">
    <div>
      <table class="table table-sm small">
        <thead><tr><th>GST rate</th><th class="num">Taxable amount</th><th class="num">CGST</th><th class="num">SGST</th></tr></thead>
        <?php foreach ($gst as $row): ?><tr><td><?= rate($row['rate']) ?>%</td><td class="num"><?= rupees($row['taxable']) ?></td>
          <td class="num"><?= rupees($row['cgst']) ?></td><td class="num"><?= rupees($row['sgst']) ?></td></tr><?php endforeach ?>
      </table>
    </div>
    <div>
      <div class="d-flex justify-content-between"><span><?= $hasDiscount ? 'Price before discount' : 'Subtotal' ?></span><span class="num"><?= money($bill['subtotal']) ?></span></div>
      <?php if ($hasDiscount): ?><div class="d-flex justify-content-between"><span>Discount (<?= rate($discount_rate) ?>%)</span><span class="num">-<?= money($bill['discount']) ?></span></div>
      <div class="d-flex justify-content-between fw-semibold border-top"><span>Price after discount</span><span class="num"><?= money($bill['subtotal'] - $bill['discount']) ?></span></div><?php endif ?>
      <div class="d-flex justify-content-between"><span>GST included</span><span class="num"><?= money($bill['gst_total']) ?></span></div>
      <?php if ($bill['round_off']): ?><div class="d-flex justify-content-between"><span>Round off</span><span class="num"><?= money($bill['round_off']) ?></span></div><?php endif ?>
      <div class="d-flex justify-content-between fw-bold fs-5 border-top pt-1"><span>Total</span><span class="num"><?= money($bill['total']) ?></span></div>
      <div class="d-flex justify-content-between"><span>Payment mode</span><span><?= e($bill['payment_mode']) ?></span></div>
      <?php if ($isCredit): ?>
      <div class="d-flex justify-content-between"><span>Paid</span><span class="num"><?= money($balance['paid']) ?></span></div>
      <div class="d-flex justify-content-between fw-semibold"><span>Due</span><span class="num"><?= money($balance['due']) ?></span></div>
      <?php endif ?>
    </div>
  </div>
  <div class="small text-secondary mt-2">Prices include GST.</div>
  <?php if ($returned['lines']): ?>
  <h2 class="mt-4">Returned medicines</h2>
  <div class="table-responsive"><table class="table table-sm">
    <thead><tr><th>Date</th><th>Medicine</th><th>Batch</th><th class="num">Qty returned</th><th class="num">Amount</th></tr></thead>
    <?php foreach ($returned['lines'] as $item): ?><tr><td class="text-nowrap"><?= show_date($item['created_at']) ?></td><td><?= e($item['label']) ?></td><td><?= e($item['batch_no']) ?></td>
      <td class="num"><?= $item['quantity'] ?></td><td class="num"><?= rupees($item['amount']) ?></td></tr><?php endforeach ?>
  </table></div>
  <div class="slip-totals"><div></div><div>
    <?php foreach ($returned['totals'] as $index => [$label, $amount]): ?><div class="d-flex justify-content-between<?= $index === 1 ? ' fw-semibold' : '' ?>"><span><?= e($label) ?></span><span class="num"><?= money($amount) ?></span></div><?php endforeach ?>
  </div></div>
  <?php endif ?>
  </div>
  <div class="slip-contact">
    <?php if ($store['store_address']): ?><div><img src="<?= asset("img/$brand/pin.jpg") ?>" alt="Address"><?= e($store['store_address']) ?></div><?php endif ?>
    <?php if ($store['store_phone']): ?><div class="text-nowrap"><img src="<?= asset("img/$brand/phone.jpg") ?>" alt="Phone"><?= e(BillDocument::phone($store['store_phone'])) ?></div><?php endif ?>
  </div>
  <img class="slip-art" src="<?= asset("img/$brand/footer.jpg") ?>" alt="">
</div>
<?php if ($isCredit): ?>
<div class="panel no-print">
  <h2>Payments</h2>
  <?php if ($payments): ?>
  <div class="table-responsive"><table class="table"><thead><tr><th>Date</th><th>Mode</th><th>User</th><th class="num">Amount</th></tr></thead>
    <?php foreach ($payments as $item): ?><tr><td><?= show_datetime($item['created_at']) ?></td><td><?= e($item['payment_mode']) ?></td><td><?= e($item['username']) ?></td><td class="num"><?= money($item['amount']) ?></td></tr><?php endforeach ?>
  </table></div>
  <?php endif ?>
  <?php if ($balance['due']): ?>
  <form method="post" action="<?= url("/billing/{$bill['id']}/payment") ?>" class="row g-3 align-items-end">
    <?= csrf() ?>
    <?= field('amount', 'Amount received (₹)', rupees($balance['due']), ['type' => 'number', 'required' => true, 'min' => '0.01', 'max' => rupees($balance['due']), 'step' => '0.01']) ?>
    <div class="col-md-3"><label class="form-label" for="payment_mode">Payment mode</label>
      <select class="form-select" id="payment_mode" name="payment_mode"><?php foreach (Payments::MODES as $mode): ?><option><?= e($mode) ?></option><?php endforeach ?></select></div>
    <div class="col-md-3"><button class="btn btn-primary">Receive payment</button></div>
  </form>
  <?php else: ?><p class="mb-0">Nothing is due on this bill.</p><?php endif ?>
</div>
<?php endif ?>
<?php if ($returns): ?>
<div class="panel no-print">
  <h2>Return details</h2>
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Date</th><th>Medicine</th><th>Batch</th><th class="num">Quantity</th><th class="num">Refund</th><th>Money back by</th><th>Reason</th></tr></thead>
    <?php foreach ($returns as $item): ?><tr><td><?= show_datetime($item['created_at']) ?></td><td><?= e($item['product_name'] . ($item['pack_units'] > 1 ? ' (loose)' : '')) ?></td><td><?= e($item['batch_no']) ?></td>
      <td class="num"><?= $item['quantity'] ?></td><td class="num"><?= money($item['amount']) ?></td><td><?= $item['cash_refund'] ? e($item['refund_mode']) : 'Due reduced' ?></td><td><?= e($item['reason']) ?></td></tr><?php endforeach ?>
  </table></div>
</div>
<?php endif ?>
