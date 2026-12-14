<?php
/** How the money goes back, and the reason. Admins also enter the PIN. $bill */
use MedCare\Services\Billing;
use MedCare\Services\Payments;
use MedCare\Web;
use Portal\Request;

$mode = Request::form('refund_mode') ?: ($bill['payment_mode'] === Billing::CREDIT ? 'CASH' : $bill['payment_mode']);
?>
<div class="row g-3 mt-0">
  <div class="col-md-4"><label class="form-label required" for="refund_mode">Money is given back by</label>
    <select class="form-select" id="refund_mode" name="refund_mode"><?php foreach (Payments::MODES as $item): ?><option<?= selected($item === $mode) ?>><?= e($item) ?></option><?php endforeach ?></select></div>
  <?php if (!Web::isAdmin()): ?><?= field('reason', 'Reason', Request::form('reason'), ['required' => true, 'width' => 'col-md-8', 'minlength' => 3, 'maxlength' => 300]) ?><?php endif ?>
</div>
<?php if (Web::isAdmin()): ?><div class="mt-3"><?= pin_fields() ?></div><?php endif ?>
