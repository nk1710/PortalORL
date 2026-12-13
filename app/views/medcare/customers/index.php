<div class="page-head"><h1>Customers</h1><a class="btn btn-primary" href="<?= url('/customers/new') ?>">Add customer</a></div>
<div class="panel">
  <?= view('medcare/search_form', ['text' => $text, 'placeholder' => 'Search by name or phone']) ?>
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table table-hover"><thead><tr><th>Name</th><th>Phone</th><th>Address</th></tr></thead>
    <?php foreach ($page->items as $item): ?><tr><td><a href="<?= url("/customers/{$item['id']}") ?>"><?= e($item['name']) ?></a></td>
      <td><?= e($item['phone']) ?></td><td><?= e($item['address']) ?></td></tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No customers found.</p><?php endif ?>
</div>
