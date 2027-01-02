<?php
use MedCare\Services\Billing;
use MedCare\Services\Payments;
use MedCare\Web;
use Portal\Request;

$posted = Request::method() === 'POST';
$value = static fn (string $name): string => $posted && Request::has($name) ? Request::form($name) : (string) $bill[$name];
$isCredit = $bill['payment_mode'] === Billing::CREDIT;
?>
<div class="page-head"><h1>Correct bill <?= e($bill['bill_no']) ?></h1><a href="<?= url("/billing/{$bill['id']}") ?>">Back to the bill</a></div>
<?php if (!Web::isManager()): ?><div class="alert alert-info py-2">This sends a request. The bill changes when a manager or admin approves it.</div><?php endif ?>

<form method="post" action="<?= url("/billing/{$bill['id']}/correct") ?>" class="panel">
  <?= csrf() ?>
  <h2>Wrong date, payment mode, patient or doctor</h2>
  <div class="row g-3">
    <?= field('bill_date', 'Bill date', substr($value('bill_date'), 0, 10), ['type' => 'date', 'required' => true, 'width' => 'col-md-3',
        'min' => min(Billing::earliestDate(), substr($bill['bill_date'], 0, 10)), 'max' => $today]) ?>
    <?php if (!$isCredit): ?>
    <div class="col-md-3"><label class="form-label" for="payment_mode">Payment mode</label>
      <select class="form-select" id="payment_mode" name="payment_mode"><?php foreach (Payments::MODES as $mode): ?><option<?= selected($mode === $value('payment_mode')) ?>><?= e($mode) ?></option><?php endforeach ?></select></div>
    <?php endif ?>
    <div class="col-md-3"><label class="form-label" for="bill_type">Bill type</label>
      <select class="form-select" id="bill_type" name="bill_type"><?php foreach (Billing::BILL_TYPES as $type): ?><option value="<?= e($type) ?>"<?= selected($type === $value('bill_type')) ?>><?= e($type ?: 'Other') ?></option><?php endforeach ?></select></div>
    <?= field('patient_no', 'Patient ID', $value('patient_no'), ['width' => 'col-md-3', 'maxlength' => 30]) ?>
    <?= field('doctor_name', 'Doctor name', $value('doctor_name'), ['width' => 'col-md-6', 'maxlength' => 100]) ?>
    <?= field('prescription_ref', 'Prescription reference', $value('prescription_ref'), ['width' => 'col-md-6', 'maxlength' => 100]) ?>
    <?= field('reason', 'Reason', $posted ? Request::form('reason') : '', ['required' => true, 'width' => 'col-12', 'minlength' => 3, 'maxlength' => 300]) ?>
    <?php if (!$isCredit): ?><div class="col-12 form-text mt-2">With another bill date, the payment moves to that day too.</div><?php endif ?>
    <div class="col-12"><button class="btn btn-primary"><?= Web::isManager() ? 'Save correction' : 'Ask for approval' ?></button></div>
  </div>
</form>

<form method="post" action="<?= url("/billing/{$bill['id']}/cancel") ?>" class="panel" data-confirm="Cancel this whole bill?">
  <?= csrf() ?>
  <h2>Wrong medicine, quantity, price, discount or customer</h2>
  <p>The whole bill is cancelled and its medicines go back into stock. The bill number stays in the list as cancelled.
    Then make a new bill: the button “Make the corrected bill” fills in the same medicines for you.</p>
  <?= view('medcare/billing/refund_fields', ['bill' => $bill]) ?>
  <button class="btn btn-danger mt-3"><?= Web::isManager() ? 'Cancel this bill' : 'Ask to cancel this bill' ?></button>
</form>
