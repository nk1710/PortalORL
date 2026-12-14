<?php
/** Status of a request with the name and note of the admin. $request */
$colours = ['PENDING' => 'warning', 'APPROVED' => 'success', 'REJECTED' => 'danger', 'CANCELLED' => 'secondary'];
?>
<span class="badge text-bg-<?= $colours[$request['status']] ?>"><?= $request['status'] === 'PENDING' ? 'Waiting' : words($request['status']) ?></span>
<?php if ($request['decided_by'] !== ''): ?><div class="small text-secondary">by <?= e($request['decided_by']) ?><?= $request['note'] !== '' ? ': ' . e($request['note']) : '' ?></div><?php endif ?>
