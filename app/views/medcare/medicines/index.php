<?php
use MedCare\Units;
use MedCare\Web;
?>
<div class="page-head">
  <h1>Medicines</h1>
  <div class="d-flex gap-2"><?php if (Web::isAdmin()): ?><a class="btn btn-outline-primary" href="<?= url('/import') ?>">Upload Excel</a><?php endif ?>
    <a class="btn btn-primary" href="<?= url('/medicines/new') ?>">Add medicine</a></div>
</div>
<div class="panel">
  <form class="row g-2 mb-3">
    <div class="col-md-6"><input class="form-control" type="search" name="q" value="<?= e($text) ?>" maxlength="100"
      placeholder="Search by medicine or company" aria-label="Search"></div>
    <div class="col-md-4"><select class="form-select" name="view" aria-label="Filter" data-submit>
      <?php foreach ($views as $key => $label): ?><option value="<?= e($key) ?>"<?= selected($key === $view) ?>><?= e($label) ?></option><?php endforeach ?>
    </select></div>
    <div class="col-md-2"><button class="btn btn-outline-primary w-100">Search</button></div>
  </form>
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table table-hover align-middle">
    <thead><tr><th>Medicine</th><th>Pack</th><th class="num">MRP</th><th class="num">Purchase</th>
      <th class="num">Selling</th><th class="num">Margin</th><th class="num">Stock</th><th>Next expiry</th></tr></thead>
    <tbody>
    <?php foreach ($page->items as $item):
        $price = $item['selling_price'] ?: $item['mrp'];
        $margin = Units::marginAmount($price, $item['purchase_price']); ?>
      <tr>
        <td><a href="<?= url("/medicines/{$item['id']}") ?>"><?= e($item['name']) ?></a>
          <?php if ($item['schedule_type']): ?><span class="badge text-bg-light border">Sch. <?= e($item['schedule_type']) ?></span><?php endif ?>
          <?php if (!$item['active']): ?><span class="badge text-bg-secondary">Inactive</span><?php endif ?>
          <div class="text-secondary small"><?= e($item['company']) ?></div></td>
        <td><?= e($item['pack_size']) ?></td>
        <td class="num<?= $item['mrp'] ? '' : ' is-needed' ?>"><?= money_or_dash($item['mrp']) ?></td>
        <td class="num<?= $item['purchase_price'] ? '' : ' is-needed' ?>"><?= money_or_dash($item['purchase_price']) ?></td>
        <td class="num"><?= money_or_dash($item['selling_price']) ?></td>
        <td class="num<?= $margin !== null && $margin < 0 ? ' text-danger' : '' ?>"><?php if ($margin === null): ?>–<?php else: ?><?= money($margin) ?>
          <div class="small text-secondary"><?= e(Units::marginPercent($price, $item['purchase_price'])) ?>%</div><?php endif ?></td>
        <td class="num"><?= e(Units::stockText($item['stock'], $item['stock_loose'])) ?>
          <?php if ($item['active'] && $item['stock'] <= $item['low_level']): ?><div><span class="badge text-bg-warning">Low</span></div><?php endif ?>
          <?php if ($item['expired_stock'] || $item['expired_loose']): ?><div class="small text-danger">+<?= e(Units::stockText($item['expired_stock'], $item['expired_loose'])) ?> expired</div><?php endif ?>
          <?php if ($item['undated_stock'] || $item['undated_loose']): ?><div class="small text-danger">+<?= e(Units::stockText($item['undated_stock'], $item['undated_loose'])) ?> without expiry date</div><?php endif ?></td>
        <td class="text-nowrap<?= $item['undated_stock'] || $item['undated_loose'] ? ' is-needed' : '' ?>"><?= show_date($item['next_expiry']) ?>
          <?php if ($item['expiring_stock'] || $item['expiring_loose']): ?><div class="small text-danger"><?= e(Units::stockText($item['expiring_stock'], $item['expiring_loose'])) ?> expiring soon</div><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No medicines found.</p><?php endif ?>
</div>
