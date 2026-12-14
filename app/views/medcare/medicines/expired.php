<div class="page-head"><h1>Expired stock</h1></div>
<div class="panel">
  <?php if ($batches): ?>
  <form method="post" data-confirm="Write off the selected batches? This sets their stock to 0.">
    <?= csrf() ?>
    <p>Select the batches to write off. Their whole stock is removed.</p>
    <div class="table-responsive"><table class="table align-middle">
      <thead><tr><th></th><th>Medicine</th><th>Batch no.</th><th>Expiry</th><th class="num">Quantity</th><th class="num">Cost</th></tr></thead>
      <?php foreach ($batches as $batch): ?><tr>
        <td><input class="form-check-input" type="checkbox" name="batch[]" value="<?= $batch['id'] ?>" id="batch-<?= $batch['id'] ?>"<?= checked(in_array($batch['id'], $selected, true)) ?>></td>
        <td><label for="batch-<?= $batch['id'] ?>"><?= e($batch['product_name']) ?></label><div class="small text-secondary"><?= e($batch['company']) ?></div></td>
        <td><?= e($batch['batch_no']) ?></td><td class="text-nowrap"><?= show_date($batch['expiry_date']) ?></td><td class="num"><?= e(MedCare\Units::stockText($batch['quantity_on_hand'], $batch['loose_quantity'])) ?></td>
        <td class="num"><?= money_or_dash($batch['cost_value']) ?></td></tr><?php endforeach ?>
    </table></div>
    <div class="mt-3"><?= pin_fields() ?></div>
    <button class="btn btn-danger mt-3">Write off selected batches</button>
  </form>
  <?php else: ?><p class="empty">There is no expired stock.</p><?php endif ?>
</div>
