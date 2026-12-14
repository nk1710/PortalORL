<?php
/** Saved expenses or deposits. $page, $address, $columns (key => label), $empty */
use MedCare\Web;
?>
<div class="panel">
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Date</th><?php foreach ($columns as $label): ?><th><?= e($label) ?></th><?php endforeach ?><th class="num">Amount</th><th>Proof</th><th>User</th><?php if (Web::isManager()): ?><th></th><?php endif ?></tr></thead>
    <?php foreach ($page->items as $item): $isCancelled = $item['cancelled_at'] !== null; ?><tr<?= $isCancelled ? ' class="text-secondary"' : '' ?>>
      <td class="text-nowrap"><?= show_date($item['entry_date']) ?></td>
      <?php foreach (array_keys($columns) as $key): ?><td><?= e($item[$key]) ?></td><?php endforeach ?>
      <td class="num"><?php if ($isCancelled): ?><s><?= money($item['amount']) ?></s><?php else: ?><?= money($item['amount']) ?><?php endif ?></td>
      <td><?php if ($item['proof']): ?><a href="<?= url("$address/{$item['id']}/proof") ?>" target="_blank">Open</a><?php endif ?></td>
      <td><?= e($item['username']) ?></td>
      <?php if (Web::isManager()): ?><td><?php if ($isCancelled): ?><span class="small">Cancelled by <?= e($item['cancelled_name']) ?>: <?= e($item['cancel_reason']) ?></span><?php else: ?>
        <form method="post" action="<?= url("$address/{$item['id']}/cancel") ?>" class="request-actions"><?= csrf() ?>
          <input class="form-control form-control-sm" name="reason" required minlength="3" maxlength="300" placeholder="Reason" aria-label="Reason for cancelling">
          <button class="btn btn-sm btn-outline-danger">Cancel</button></form><?php endif ?></td><?php endif ?>
    </tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty"><?= e($empty) ?></p><?php endif ?>
</div>
