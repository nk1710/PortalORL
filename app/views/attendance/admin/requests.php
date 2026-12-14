<?php
use Attendance\Services\Leaves;
$show = $isOpen ? '' : 'all';
$decide = static function (string $kind, array $request) use ($show): string {
    $canReject = $request['status'] === 'PENDING' || ($kind === 'leave' && $request['status'] === 'APPROVED');
    if (!$canReject) {
        return '';
    }
    return '<form method="post" class="decide" action="' . hr_url("/admin/requests/$kind/{$request['id']}") . '">' . csrf()
        . '<input type="hidden" name="show" value="' . e($show) . '">'
        . '<input class="form-control form-control-sm" name="note" maxlength="300" placeholder="Note (optional)" aria-label="Note">'
        . ($request['status'] === 'PENDING' ? '<button class="btn btn-sm btn-primary" name="decision" value="approve">Approve</button>' : '')
        . '<button class="btn btn-sm btn-outline-danger" name="decision" value="reject">' . ($request['status'] === 'PENDING' ? 'Reject' : 'Take back') . '</button></form>';
};
?>
<div class="page-head"><h1>Requests</h1>
  <div class="btn-group"><a class="btn btn-outline-primary<?= $isOpen ? ' active' : '' ?>" href="<?= hr_url('/admin/requests') ?>">Waiting</a>
    <a class="btn btn-outline-primary<?= $isOpen ? '' : ' active' ?>" href="<?= hr_url('/admin/requests', ['show' => 'all']) ?>">All</a></div></div>
<div class="panel">
  <h2>Leave</h2>
  <?php if (!$leaves): ?><p class="empty">No leave requests.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Employee</th><th>From</th><th>To</th><th class="num">Days</th><th>Kind</th><th class="num">Paid leave left</th><th>Reason</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($leaves as $request): ?>
    <tr><td><?= e($request['name']) ?><div class="small text-secondary"><?= e($request['code']) ?></div></td><td class="text-nowrap"><?= show_date($request['from_day']) ?></td><td class="text-nowrap"><?= show_date($request['to_day']) ?></td>
      <td class="num"><?= days($request['halves']) ?></td><td><?= e(Leaves::KINDS[$request['kind']]) ?></td><td class="num"><?= days($balances[$request['employee_id']]) ?></td><td><?= e($request['reason']) ?></td>
      <td><?= view('attendance/request_status', ['request' => $request]) ?></td><td><?= $decide('leave', $request) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
<div class="panel">
  <h2>Regularization</h2>
  <?php if (!$corrections): ?><p class="empty">No regularization requests.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Employee</th><th>Day</th><th>In</th><th>Out</th><th>Reason</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($corrections as $request): ?>
    <tr><td><a href="<?= e(hr_url("/admin/attendance/{$request['employee_id']}", ['month' => substr($request['day'], 0, 7)])) ?>"><?= e($request['name']) ?></a><div class="small text-secondary"><?= e($request['code']) ?></div></td>
      <td class="text-nowrap"><?= show_date($request['day']) ?></td><td><?= e($request['in_time']) ?></td><td><?= e($request['out_time']) ?></td><td><?= e($request['reason']) ?></td>
      <td><?= view('attendance/request_status', ['request' => $request]) ?></td><td><?= $decide('regularization', $request) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
<form method="post" action="<?= hr_url('/admin/requests/new') ?>" class="panel">
  <?= csrf() ?>
  <h2>Enter leave for an employee</h2>
  <p class="text-secondary">For example after a phone call. It is approved at once.</p>
  <div class="row g-3">
    <?= choice('employee_id', 'Employee', ['' => 'Please choose'] + array_combine(array_column($employees, 'id'), array_map(static fn (array $row): string => "{$row['name']} ({$row['code']})", $employees)), '', 'col-12') ?>
    <?= view('attendance/leave_fields') ?>
    <div class="col-12"><button class="btn btn-primary">Save leave</button></div>
  </div>
</form>
