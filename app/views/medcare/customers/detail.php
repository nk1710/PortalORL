<div class="page-head"><h1><?= e($customer['name']) ?></h1><a href="<?= url('/customers') ?>">All customers</a></div>
<div class="panel">Phone: <?= e($customer['phone'] ?: 'not given') ?><br>Address: <?= e($customer['address'] ?: 'not given') ?></div>
<div class="panel"><h2>Bill history</h2>
  <?php if ($page->items): ?><?= view('medcare/billing/table', ['bills' => $page->items, 'show_customer' => false]) ?><?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No bills yet.</p><?php endif ?></div>
