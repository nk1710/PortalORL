<?php
use MedCare\Services\Audit;
?>
<div class="page-head"><h1>Medicine changes</h1></div>
<div class="panel">
  <?= view('medcare/search_form', ['text' => $text, 'placeholder' => 'Search by user or medicine']) ?>
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table request-list"><thead><tr><th>Date</th><th>User</th><th>Medicine</th><th>Change</th><th>Reason</th></tr></thead>
    <?php foreach ($page->items as $entry): ?><tr><td class="text-nowrap"><?= show_datetime($entry['created_at']) ?></td>
      <td><?= e($entry['username']) ?><div class="small text-secondary"><?= words($entry['role'] ?? '') ?></div></td>
      <td><?php if ($entry['medicine'] !== null): ?><a href="<?= url("/medicines/{$entry['product_id']}") ?>"><?= e($entry['medicine']) ?></a><?php endif ?></td>
      <td><div class="fw-semibold"><?= e(Audit::title($entry)) ?></div>
        <ul class="list-unstyled change-list"><?php foreach (Audit::describe($entry, 'medicine') as $line): ?><li><?= e($line) ?></li><?php endforeach ?></ul></td>
      <td><?= e($entry['reason']) ?></td></tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No changes found.</p><?php endif ?>
</div>
