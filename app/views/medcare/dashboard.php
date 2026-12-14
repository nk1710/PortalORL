<?php $sales = $figures['today']; ?>
<div class="page-head"><h1>Dashboard</h1><a class="btn btn-primary" href="<?= url('/billing/new') ?>">New bill</a></div>
<div class="row g-3 mb-3">
  <div class="col-6 col-xl-3"><div class="tile"><div class="label">Sales today</div><div class="value"><?= money($sales['net_sales']) ?></div>
    <a href="<?= url('/reports/sales-by-day') ?>">Sales report</a></div></div>
  <div class="col-6 col-xl-3"><div class="tile"><div class="label">Profit today</div><div class="value"><?= money($sales['profit']) ?></div>
    <?php if ($sales['without_cost']): ?><div class="small text-danger">Without <?= money($sales['without_cost']) ?> of sales that have no purchase price</div><?php endif ?>
    <a href="<?= url('/reports/profit') ?>">Profit report</a></div></div>
  <div class="col-6 col-xl-3"><div class="tile"><div class="label">Low stock</div><div class="value"><?= $figures['low'] ?></div>
    <a href="<?= url('/medicines', ['view' => 'low']) ?>">Show medicines</a></div></div>
  <div class="col-6 col-xl-3"><div class="tile"><div class="label">Expiring in 30 days</div><div class="value"><?= $figures['expiring'] ?></div>
    <a href="<?= url('/medicines', ['view' => 'expiring']) ?>">Show medicines</a></div></div>
</div>
<div class="panel">
  <h2>Top 5 selling items, last <?= $figures['top_days'] ?> days</h2>
  <?php if ($figures['top_items']): ?>
  <div class="table-responsive"><table class="table"><thead><tr><th>Medicine</th><th>Company</th><th class="num">Quantity</th><th class="num">Net sales</th></tr></thead>
    <?php foreach ($figures['top_items'] as $item): ?><tr><td><?= e($item['name']) ?></td><td><?= e($item['company']) ?></td><td class="num"><?= e(MedCare\Units::stockText($item['quantity'], $item['loose'])) ?></td>
      <td class="num"><?= money($item['net_sales']) ?></td></tr><?php endforeach ?></table></div>
  <?php else: ?><p class="empty">No sales yet.</p><?php endif ?>
</div>
