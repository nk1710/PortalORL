<?php
use MedCare\Services\Billing;
use MedCare\Web;

$lock = $can_change_discount ? '' : ' disabled';
?>
<div class="page-head"><h1>New bill</h1><a href="<?= url('/billing') ?>">All bills</a></div>
<?php if ($copy): ?><div class="alert alert-info py-2">This starts with the medicines of bill <?= e($copy['bill_no']) ?>. Correct what was wrong, then save it as a new bill.</div><?php endif ?>
<form id="bill-form" method="dialog" data-token="<?= e($token) ?>"<?= $copy ? ' data-copy="' . e(json_encode($copy)) . '"' : '' ?>>
  <div class="row g-3">
    <div class="col-xl-8">
      <div class="panel">
        <div class="position-relative mb-3">
          <label class="form-label" for="search">Add medicine</label>
          <input class="form-control form-control-lg" id="search" type="search" autocomplete="off" autofocus placeholder="Type a medicine or company name, then press Enter">
          <div class="list-group search-results" id="results"></div>
        </div>
        <div class="table-responsive"><table class="table align-middle bill-lines">
          <thead><tr><th>Medicine</th><th>Batch and expiry</th><th class="num">Rate</th><th class="quantity-column">Strips and tablets</th><th class="num">Amount</th><th></th></tr></thead>
          <tbody id="lines"></tbody>
        </table></div>
        <p class="empty" id="no-lines">The bill is empty.</p>
      </div>
      <div class="panel">
        <h2>Patient and doctor</h2>
        <div class="row g-3">
          <div class="col-md-3"><label class="form-label" for="bill_type">Bill type</label>
            <select class="form-select" id="bill_type"><?php foreach (Billing::BILL_TYPES as $type): ?><option value="<?= e($type) ?>"><?= e($type ?: 'Other') ?></option><?php endforeach ?></select></div>
          <?= field('patient_no', 'Patient ID (optional)', '', ['width' => 'col-md-3', 'maxlength' => 30]) ?>
          <?= field('doctor_name', 'Doctor name', '', ['width' => 'col-md-6', 'maxlength' => 100]) ?>
          <div class="col-12" id="prescription" hidden>
            <p class="mb-2">This bill contains a scheduled drug, so the doctor name and prescription reference are required.</p>
            <label class="form-label required" for="prescription_ref">Prescription reference</label>
            <input class="form-control" id="prescription_ref" required maxlength="100">
          </div>
        </div>
      </div>
    </div>
    <div class="col-xl-4">
      <div class="panel">
        <h2>Customer</h2>
        <select class="form-select mb-2" id="customer_type" aria-label="Customer type">
          <option value="walkin">Walk-in, no details</option>
          <option value="existing">Existing customer</option>
          <option value="new">New customer</option>
        </select>
        <div id="existing" hidden>
          <div class="position-relative"><input class="form-control" id="customer_search" type="search" autocomplete="off" placeholder="Name or phone" aria-label="Search customer">
            <div class="list-group search-results" id="customer_results"></div></div>
          <div class="mt-2" id="chosen">No customer chosen.</div>
        </div>
        <div id="new" class="row g-2" hidden>
          <?= field('customer_name', 'Name', '', ['required' => true, 'width' => 'col-12', 'maxlength' => 100]) ?>
          <?= field('customer_phone', 'Phone (optional)', '', ['type' => 'tel', 'width' => 'col-12', 'maxlength' => 20, 'pattern' => '[0-9 +\-]{10,20}', 'title' => '10 digit phone number']) ?>
          <?= field('customer_address', 'Address (optional)', '', ['width' => 'col-12', 'maxlength' => 300]) ?>
        </div>
      </div>
      <div class="panel">
        <label class="form-label" for="discount">Discount</label>
        <div class="input-group mb-3">
          <input class="form-control" id="discount" type="number" min="0" step="0.01" placeholder="0" value="<?= $store['bill_discount_rate'] ? rate($store['bill_discount_rate']) : '' ?>"<?= $lock ?>>
          <select class="form-select discount-type" id="discount_type" aria-label="Discount type"<?= $lock ?>><option value="percent">%</option><option value="amount">₹</option></select>
          <?php if ($lock): ?><div class="form-text w-100">Set by the admin for all bills.</div><?php endif ?>
        </div>
        <label class="form-label" for="bill_date">Bill date</label>
        <input class="form-control mb-3" id="bill_date" type="date" value="<?= e($today) ?>" min="<?= e(Billing::earliestDate()) ?>" max="<?= e($today) ?>" required>
        <div class="pin-box mb-3" id="other_date" hidden>
          <label class="form-label required" for="date_reason">Why is the bill not from today?</label>
          <input class="form-control" id="date_reason" minlength="3" maxlength="300" disabled required>
          <div class="form-text">The sale and its payment count for that day. For money received today, choose CREDIT and receive the payment on the bill.
            <?= Web::isManager() ? '' : 'A manager or admin has to approve the date.' ?></div>
        </div>
        <label class="form-label" for="payment_mode">Payment mode</label>
        <select class="form-select mb-3" id="payment_mode"><?php foreach (Billing::PAYMENT_MODES as $mode): ?><option value="<?= e($mode) ?>"><?= $mode === Billing::CREDIT ? 'CREDIT (pay later)' : e($mode) ?></option><?php endforeach ?></select>
        <div class="d-flex justify-content-between"><span>Subtotal</span><span id="subtotal">₹0.00</span></div>
        <div class="d-flex justify-content-between"><span>Discount</span><span id="discount_total">₹0.00</span></div>
        <div class="d-flex justify-content-between text-secondary"><span>GST included</span><span id="gst_total">₹0.00</span></div>
        <div class="d-flex justify-content-between"><span>Round off</span><span id="round_off">₹0.00</span></div>
        <div class="d-flex justify-content-between fs-4 fw-semibold border-top mt-2 pt-2"><span>Total</span><span id="total">₹0.00</span></div>
        <div class="alert alert-danger mt-3 mb-0" id="errors" role="alert" hidden></div>
        <button class="btn btn-primary btn-lg w-100 mt-3" id="save" disabled>Save bill</button>
      </div>
    </div>
  </div>
</form>
<script src="<?= asset('js/picker.js') ?>" defer></script>
<script src="<?= asset('js/billing.js') ?>" defer data-medicines="<?= url('/medicines/search') ?>" data-customers="<?= url('/customers/search') ?>"
  data-quote="<?= url('/billing/quote') ?>" data-save="<?= url('/billing/new') ?>"></script>
