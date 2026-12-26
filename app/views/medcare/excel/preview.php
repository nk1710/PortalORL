<?php
use MedCare\Branches;
use MedCare\Services\ImportPlan;

$tiles = ['New medicines' => $plan->count('Create'), 'Rows with updates' => $plan->count('Update'),
    'Rows without changes' => $plan->count('No change'), 'Rows skipped' => count($plan->errors)];
$tabs = ['' => ['Valid rows', count($plan->rows)], 'check' => ['Please check', count($plan->toCheck())],
    'errors' => ['Skipped rows', count($plan->errors)]];
$withGstAdded = array_filter([$basis['sale'] ? 'selling price' : '', $basis['purchase'] ? 'purchase price' : '']);
?>
<div class="page-head"><h1>Import preview · <?= e(Branches::label()) ?></h1><span class="text-secondary"><?= e($file_name) ?></span></div>
<div class="row g-3 mb-3">
  <?php foreach ($tiles as $label => $count): ?>
  <div class="col-6 col-md-3"><div class="tile"><div class="label"><?= e($label) ?></div><div class="value"><?= $count ?></div></div></div>
  <?php endforeach ?>
</div>
<div class="panel">
  <ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $key => [$label, $count]): ?>
    <li class="nav-item"><a class="nav-link<?= $show === $key ? ' active' : '' ?>" href="<?= url("/import/$token/preview", ['show' => $key]) ?>"><?= e($label) ?> (<?= $count ?>)</a></li>
    <?php endforeach ?>
  </ul>
  <?php if ($withGstAdded): ?><p class="text-secondary">GST has been added to the <?= e(implode(' and ', $withGstAdded)) ?> of the file, because this app stores prices with GST.</p><?php endif ?>
  <?php if (!$page->items): ?><p class="empty">No rows.</p>
  <?php elseif ($show === 'errors'): ?>
  <div class="table-responsive"><table class="table"><thead><tr><th>Row</th><th>Medicine</th><th>Reason</th></tr></thead>
    <?php foreach ($page->items as $error): ?><tr><td><?= $error['row_number'] ?></td><td><?= e($error['name'] ?: '(empty)') ?></td>
      <td class="text-danger"><?= e(implode('; ', $error['reasons'])) ?></td></tr><?php endforeach ?>
  </table></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table"><thead><tr><th>Row</th><th>Action</th><th>Medicine</th><th class="num">MRP</th><th class="num">Purchase</th>
      <th class="num">Selling</th><th>Batch</th><th>Expiry</th><th class="num">Qty</th><th>Changes and warnings</th></tr></thead>
    <?php foreach ($page->items as $row): $item = $row['parsed']; ?><tr>
      <td><?= $row['row_number'] ?></td><td><?= e(ImportPlan::action($row)) ?></td>
      <td><?= e($item['name']) ?><div class="small text-secondary"><?= e(implode(' · ', array_filter([$item['company'], $item['pack_size']]))) ?></div></td>
      <td class="num"><?= money_or_dash($item['mrp']) ?></td><td class="num"><?= money_or_dash($item['purchase_price']) ?></td>
      <td class="num"><?= money_or_dash($item['selling_price']) ?></td><td><?= e($row['batch_no']) ?></td>
      <td class="text-nowrap"><?= show_date($item['expiry_date']) ?></td>
      <td class="num"><?= e($item['quantity']) ?><?php if ($item['loose_quantity']): ?><div class="small text-secondary">+ <?= $item['loose_quantity'] ?> loose</div><?php endif ?></td>
      <td class="small"><?php foreach (ImportPlan::describe($row) as $line): ?><div><?= e($line) ?></div><?php endforeach ?>
        <?php if ($row['blanks']): ?><div class="text-secondary">Left blank: <?= e(implode(', ', $row['blanks'])) ?></div><?php endif ?>
        <?php foreach ($row['warnings'] as $warning): ?><div class="text-danger"><?= e($warning) ?></div><?php endforeach ?></td>
    </tr><?php endforeach ?>
  </table></div>
  <?php endif ?>
  <?= view('medcare/pager', ['page' => $page]) ?>
</div>
<?php if ($plan->rows): ?>
<form method="post" class="panel">
  <?= csrf() ?>
  <input type="hidden" name="digest" value="<?= e($plan->digest()) ?>">
  <h2>Confirm import</h2>
  <div class="alert alert-warning">This stock goes to <strong><?= e(Branches::label()) ?></strong>. If the medicine is in another branch,
    press Cancel import and upload the file again.</div>
  <p><?= count($plan->rows) ?> valid rows will be imported. If anything fails, nothing is changed.</p>
  <?= pin_fields() ?>
  <button class="btn btn-primary mt-3">Import <?= count($plan->rows) ?> rows into <?= e(Branches::label()) ?></button>
</form>
<?php endif ?>
<form method="post" action="<?= url("/import/$token/cancel") ?>" class="d-flex gap-2 flex-wrap">
  <?= csrf() ?>
  <a class="btn btn-outline-primary" href="<?= url("/import/$token/mapping") ?>">Change column mapping</a>
  <button class="btn btn-outline-secondary">Cancel import</button>
</form>
