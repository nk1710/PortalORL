<?php
use MedCare\Services\BillRequests;
use MedCare\Web;

$badges = ['PENDING' => 'text-bg-warning', 'APPROVED' => 'text-bg-success', 'REJECTED' => 'text-bg-secondary'];
?>
<?= view('medcare/request_tabs', ['waiting' => $waiting, 'active' => '/requests']) ?>
<div class="panel">
  <?php if (!Web::isManager()): ?><p class="text-secondary">Your requests to correct, return or cancel a bill. To make one, open the bill.</p><?php endif ?>
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table align-middle request-list">
    <thead><tr><th>Bill</th><th>Request</th><th>Reason</th><th>Asked by</th><th>Status</th></tr></thead>
    <?php foreach ($page->items as $item): $isPending = $item['status'] === 'PENDING'; ?><tr>
      <td><a href="<?= url("/billing/{$item['bill_id']}") ?>"><?= e($item['bill_no']) ?></a>
        <div class="small text-secondary text-nowrap"><?= money($item['total']) ?>, <?= e($item['payment_mode']) ?></div></td>
      <td><strong><?= e(BillRequests::KINDS[$item['kind']]) ?></strong>
        <?php foreach (BillRequests::describe($item['kind'], json_decode($item['data'], true)) as $line): ?><div class="small"><?= e($line) ?></div><?php endforeach ?></td>
      <td><?= e($item['reason']) ?></td>
      <td><?= e($item['username']) ?><div class="small text-secondary text-nowrap"><?= show_datetime($item['created_at']) ?></div></td>
      <td><?php if ($isPending && Web::isManager()): ?>
        <form method="post" action="<?= url("/requests/{$item['id']}") ?>" class="request-actions"><?= csrf() ?>
          <button disabled hidden></button><?php /* Enter in the answer must not press "Approve". */ ?>
          <input class="form-control form-control-sm" name="answer" maxlength="300" placeholder="Answer (needed to reject)" aria-label="Answer">
          <button class="btn btn-sm btn-primary" name="decision" value="approve">Approve</button>
          <button class="btn btn-sm btn-outline-danger" name="decision" value="reject">Reject</button></form>
        <?php else: ?><span class="badge <?= $badges[$item['status']] ?>"><?= words($item['status']) ?></span>
          <?php if (!$isPending): ?><div class="small text-secondary"><?= e($item['decided_name']) ?>, <?= show_datetime($item['decided_at']) ?></div>
          <?php if ($item['answer']): ?><div class="small"><?= e($item['answer']) ?></div><?php endif ?><?php endif ?><?php endif ?></td>
    </tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No requests yet.</p><?php endif ?>
</div>
