<?php
use MedCare\Services\MedicineRequests;
use MedCare\Web;

$badges = ['PENDING' => 'text-bg-warning', 'APPROVED' => 'text-bg-success', 'REJECTED' => 'text-bg-secondary'];
?>
<?= view('medcare/request_tabs', ['waiting' => $waiting, 'active' => '/requests/medicines']) ?>
<div class="panel">
  <?php if (!Web::isManager()): ?><p class="text-secondary">Your changes of medicines. A medicine really changes only when the manager or an admin approves it.</p><?php endif ?>
  <?php if ($items): ?>
  <div class="table-responsive"><table class="table align-middle request-list">
    <thead><tr><th>Medicine</th><th>Change</th><th>Reason</th><th>Asked by</th><th>Status</th></tr></thead>
    <?php foreach ($items as $item): $isPending = $item['status'] === 'PENDING'; ?><tr>
      <td><a href="<?= url("/medicines/{$item['product_id']}") ?>"><?= e($item['medicine']) ?></a>
        <div class="small text-secondary"><?= e($item['company']) ?></div></td>
      <td><ul class="list-unstyled change-list"><?php foreach (MedicineRequests::describe($item['data'], $item['batch_no']) as $line): ?><li><?= e($line) ?></li><?php endforeach ?></ul></td>
      <td><?= e($item['reason']) ?></td>
      <td><?= e($item['username']) ?><div class="small text-secondary text-nowrap"><?= show_datetime($item['created_at']) ?></div></td>
      <td><?php if ($isPending && Web::isManager()): ?>
        <form method="post" action="<?= url("/requests/medicines/{$item['id']}") ?>" class="request-actions"><?= csrf() ?>
          <button disabled hidden></button><?php /* Enter in a field must not press "Approve". */ ?>
          <?php if ($item['needs_pin']): ?><input class="form-control form-control-sm" type="password" name="admin_pin" inputmode="numeric" maxlength="8" autocomplete="off" placeholder="Admin PIN" aria-label="Admin PIN"><?php endif ?>
          <input class="form-control form-control-sm" name="answer" maxlength="300" placeholder="Answer (needed to reject)" aria-label="Answer">
          <button class="btn btn-sm btn-primary" name="decision" value="approve">Approve</button>
          <button class="btn btn-sm btn-outline-danger" name="decision" value="reject">Reject</button>
          <?php if ($item['needs_pin']): ?><div class="small text-secondary">A known price or the GST changes, so the admin PIN is needed.</div><?php endif ?></form>
        <?php else: ?><span class="badge <?= $badges[$item['status']] ?>"><?= $isPending ? 'Waiting for approval' : words($item['status']) ?></span>
          <?php if (!$isPending): ?><div class="small text-secondary"><?= e($item['decided_name']) ?>, <?= show_datetime($item['decided_at']) ?></div>
          <?php if ($item['answer']): ?><div class="small"><?= e($item['answer']) ?></div><?php endif ?><?php endif ?><?php endif ?></td>
    </tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No requests yet.</p><?php endif ?>
</div>
