<div class="page-head"><h1>Purchases</h1><a class="btn btn-primary" href="<?= url('/purchases/new') ?>">Record purchase</a></div>
<div class="panel">
  <?= view('medcare/search_form', ['text' => $text, 'placeholder' => 'Search by supplier or invoice number']) ?>
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table table-hover">
    <thead><tr><th>Date</th><th>Supplier</th><th>Invoice no.</th><th class="num">Total</th></tr></thead>
    <?php foreach ($page->items as $item): ?><tr><td class="text-nowrap"><?= show_date($item['purchase_date']) ?></td><td><?= e($item['supplier']) ?></td>
      <td><a href="<?= url("/purchases/{$item['id']}") ?>"><?= e($item['invoice_no']) ?></a></td>
      <td class="num"><?= money($item['total']) ?></td></tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No purchases found.</p><?php endif ?>
</div>
