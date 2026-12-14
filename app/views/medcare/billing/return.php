<?php
use MedCare\Web;
use Portal\Request;
?>
<div class="page-head"><h1>Return items of bill <?= e($bill['bill_no']) ?></h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p>Returned items go back into stock. Lines marked (loose) are counted in tablets. The refund is the amount paid for them, after any discount. On an unpaid credit bill it first reduces the amount due.</p>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Medicine</th><th>Batch</th><th class="num">Sold</th><th class="num">Already returned</th><th class="num">Amount paid</th><th class="quantity-column">Return now</th></tr></thead>
    <?php foreach ($items as $item): $left = $item['quantity'] - $item['returned']; ?><tr>
      <td><?= e($item['label']) ?></td><td><?= e($item['batch_no']) ?></td><td class="num"><?= $item['quantity'] ?></td><td class="num"><?= $item['returned'] ?></td>
      <td class="num"><?= money($item['amount']) ?></td>
      <td><input class="form-control" type="number" name="quantity-<?= $item['id'] ?>" min="0" max="<?= $left ?>" step="1"<?= $left ? '' : ' disabled' ?>
        value="<?= e(Request::form("quantity-{$item['id']}", '0')) ?>" aria-label="Quantity of <?= e($item['label']) ?> to return"></td></tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/billing/refund_fields', ['bill' => $bill]) ?>
  <button class="btn btn-primary mt-3"><?= Web::isManager() ? 'Save return' : 'Ask for approval' ?></button>
  <a class="btn btn-outline-secondary mt-3" href="<?= url("/billing/{$bill['id']}") ?>">Cancel</a>
</form>
