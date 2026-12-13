<div class="page-head"><h1>Invoice <?= e($purchase['invoice_no']) ?></h1><a href="<?= url('/purchases') ?>">All purchases</a></div>
<div class="panel">
  <p><?= e($purchase['supplier']) ?>, <?= show_date($purchase['purchase_date']) ?>. Recorded by <?= e($purchase['username']) ?> on <?= show_datetime($purchase['created_at']) ?>.</p>
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Medicine</th><th>Batch no.</th><th>Expiry</th><th class="num">Quantity</th><th class="num">Price</th><th class="num">Amount</th></tr></thead>
    <?php foreach ($items as $item): ?><tr><td><?= e($item['name']) ?><div class="small text-secondary"><?= e($item['company']) ?></div></td><td><?= e($item['batch_no']) ?></td>
      <td class="text-nowrap"><?= show_date($item['expiry_date']) ?></td><td class="num"><?= $item['quantity'] ?></td><td class="num"><?= money($item['purchase_price']) ?></td>
      <td class="num"><?= money($item['quantity'] * $item['purchase_price']) ?></td></tr><?php endforeach ?>
    <tr class="fw-semibold"><td colspan="5">Total</td><td class="num"><?= money($purchase['total']) ?></td></tr>
  </table></div>
</div>
