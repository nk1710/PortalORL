<?php
use MedCare\Units;
use MedCare\Web;

$price = $product['selling_price'] ?: $product['mrp'];
$margin = Units::marginAmount($price, $product['purchase_price']);
$gst = $product['gst_rate'] === null ? Units::formatRate($store['default_gst_rate']) . '% (store default)'
    : Units::formatRate($product['gst_rate']) . '%';
$tiles = [
    'MRP' => Units::formatMoney($product['mrp']) ?: 'Not set',
    'Purchase price' => Units::formatMoney($product['purchase_price']) ?: 'Not set',
    'Selling price' => Units::formatMoney($product['selling_price']) ?: ($product['mrp'] ? 'Not set, MRP is used' : 'Not set'),
    'Margin' => $margin === null ? 'Not known'
        : Units::formatMoney($margin) . ' (' . Units::marginPercent($price, $product['purchase_price']) . '%)',
    'GST and HSN' => "$gst, HSN " . ($product['hsn_code'] ?: 'not set'),
    'Tablets per strip' => match ($product['units_per_pack']) {
        null => 'Not known, billing will ask',
        1 => '1 (not sold loose)',
        default => $product['units_per_pack'] . ($price ? ', 1 tablet costs '
            . Units::formatMoney(Units::share($price, 1, $product['units_per_pack'])) : ''),
    },
    'Schedule' => $product['schedule_type'] ?: 'None',
];
?>
<div class="page-head">
  <div><h1><?= e($product['name']) ?></h1>
    <div class="text-secondary"><?= e(implode(' · ', array_filter([$product['company'], $product['pack_size']]))) ?>
      <?php if (!$product['active']): ?><span class="badge text-bg-secondary">Inactive</span><?php endif ?></div></div>
  <a class="btn btn-primary" href="<?= url("/medicines/{$product['id']}/edit") ?>">Edit</a>
</div>
<?= view('medcare/medicines/waiting', ['requests' => $requests]) ?>
<div class="row g-3 mb-3">
  <?php foreach ($tiles as $label => $text): ?>
  <div class="col-6 col-md-4"><div class="tile"><div class="label"><?= e($label) ?></div><div class="fs-5 fw-semibold"><?= e($text) ?></div></div></div>
  <?php endforeach ?>
</div>
<div class="panel">
  <h2>Batches</h2>
  <?php if ($batches): ?>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Batch no.</th><th>Vendor</th><th>Expiry</th><th class="num">MRP</th><th class="num">Selling</th><th class="num">Cost</th><th class="num">Quantity</th><th></th></tr></thead>
    <?php foreach ($batches as $batch): ?>
    <tr>
      <td><?= e($batch['batch_no']) ?></td>
      <td><?= e($batch['vendor']) ?></td>
      <td class="text-nowrap"><?php if ($batch['expiry_date']): ?><?= show_date($batch['expiry_date']) ?>
          <?php if ($batch['expiry_date'] < $today): ?><span class="badge text-bg-danger">Expired</span><?php endif ?>
        <?php elseif (!Web::isManager() && in_array($batch['id'], array_column($requests, 'batch_id'), true)): ?><span class="badge text-bg-warning">Waiting for approval</span>
        <?php else: ?><form method="post" action="<?= url("/medicines/batches/{$batch['id']}/expiry") ?>" class="d-flex gap-2"><?= csrf() ?>
          <input class="form-control form-control-sm date-input" type="date" name="expiry_date" required aria-label="Expiry date of batch <?= e($batch['batch_no']) ?>">
          <button class="btn btn-sm btn-outline-primary"><?= Web::isManager() ? 'Save' : 'Send for approval' ?></button></form><?php endif ?></td>
      <td class="num"><?= money_or_dash($batch['list_mrp']) ?></td>
      <td class="num"><?= money_or_dash($batch['rate']) ?></td>
      <td class="num"><?= money_or_dash($batch['purchase_price']) ?></td>
      <td class="num"><?= $batch['quantity_on_hand'] ?><?php if ($batch['loose_quantity']): ?><div class="small text-secondary">+ <?= $batch['loose_quantity'] ?> loose</div><?php endif ?></td>
      <td class="text-end text-nowrap"><?php if (Web::isAdmin()): ?><a href="<?= url("/medicines/batches/{$batch['id']}/adjust") ?>">Correct stock</a><br>
        <a href="<?= url("/medicines/batches/{$batch['id']}/prices") ?>">Edit prices</a><?php endif ?></td>
    </tr>
    <?php endforeach ?>
  </table></div>
  <?php else: ?><p class="empty">No batches yet.</p><?php endif ?>
</div>
<div class="panel">
  <h2>Stock ledger</h2>
  <?php if ($ledger->items): ?>
  <div class="table-responsive"><table class="table">
    <thead><tr><th>Date</th><th>Movement</th><th>Batch</th><th class="num">Quantity</th><th>Reference</th><th>User</th></tr></thead>
    <?php foreach ($ledger->items as $entry): ?>
    <tr><td class="text-nowrap"><?= show_datetime($entry['created_at']) ?></td><td><?= words($entry['movement_type']) ?></td>
      <td><?= e($entry['batch_no']) ?></td><td class="num text-nowrap"><?= e(implode(', ', array_filter([
        $entry['quantity'] ? sprintf('%+d', $entry['quantity']) : '', $entry['loose'] ? sprintf('%+d loose', $entry['loose']) : '']))) ?></td>
      <td><?= e($entry['reference']) ?></td><td><?= e($entry['username']) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $ledger]) ?>
  <?php else: ?><p class="empty">No stock movements yet.</p><?php endif ?>
</div>
