<?php
use Attendance\Services\Leaves;
use Attendance\Web;
$area = Web::area();
$show = $isOpen ? '' : 'all';
$decide = static function (string $kind, array $request) use ($show, $area): string {
    $canReject = $request['status'] === 'PENDING' || ($kind === 'leave' && $request['status'] === 'APPROVED');
    if (!$canReject) {
        return '';
    }
    return '<form method="post" class="decide" action="' . hr_url("$area/requests/$kind/{$request['id']}") . '">' . csrf()
        . '<input type="hidden" name="show" value="' . e($show) . '">'
        . '<input class="form-control form-control-sm" name="note" maxlength="300" placeholder="Note (optional)" aria-label="Note">'
        . ($request['status'] === 'PENDING' ? '<button class="btn btn-sm btn-primary" name="decision" value="approve">Approve</button>' : '')
        . '<button class="btn btn-sm btn-outline-danger" name="decision" value="reject">' . ($request['status'] === 'PENDING' ? 'Reject' : 'Take back') . '</button></form>';
};
?>
<div class="page-head"><h1><?= Web::isAdmin() ? 'Requests' : 'Requests of my team' ?></h1>
  <div class="btn-group"><a class="btn btn-outline-primary<?= $isOpen ? ' active' : '' ?>" href="<?= hr_url("$area/requests") ?>">Waiting</a>
    <a class="btn btn-outline-primary<?= $isOpen ? '' : ' active' ?>" href="<?= hr_url("$area/requests", ['show' => 'all']) ?>">All</a></div></div>
<div class="panel">
  <h2>Leave</h2>
  <?php if (!$leaves): ?><p class="empty">No leave requests.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0 stack">
    <thead><tr><th>Employee</th><th>From</th><th>To</th><th class="num">Days</th><th>Kind</th><th class="num">Paid leave left</th><th>Reason</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($leaves as $request): ?>
    <tr><td><?= e($request['name']) ?><div class="small text-secondary"><?= e($request['code']) ?></div></td><td class="text-nowrap" data-label="From"><?= show_date($request['from_day']) ?></td><td class="text-nowrap" data-label="To"><?= show_date($request['to_day']) ?></td>
      <td class="num" data-label="Days"><?= days($request['halves']) ?></td><td data-label="Kind"><?= e(Leaves::KINDS[$request['kind']]) ?></td><td class="num" data-label="Paid leave left"><?= days($balances[$request['employee_id']]) ?></td><td data-label="Reason"><?= e($request['reason']) ?></td>
      <td data-label="Status"><div><?= view('attendance/request_status', ['request' => $request]) ?></div></td><td><?= $decide('leave', $request) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
<div class="panel">
  <h2>Regularization</h2>
  <?php if (!$corrections): ?><p class="empty">No regularization requests.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0 stack">
    <thead><tr><th>Employee</th><th>Day</th><th>In</th><th>Out</th><th>Reason</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($corrections as $request): ?>
    <tr><td><a href="<?= e(hr_url("$area/attendance/{$request['employee_id']}", ['month' => substr($request['day'], 0, 7)])) ?>"><?= e($request['name']) ?></a><div class="small text-secondary"><?= e($request['code']) ?></div></td>
      <td class="text-nowrap" data-label="Day"><?= show_date($request['day']) ?></td><td data-label="In"><?= e($request['in_time']) ?></td><td data-label="Out"><?= e($request['out_time']) ?></td><td data-label="Reason"><?= e($request['reason']) ?></td>
      <td data-label="Status"><div><?= view('attendance/request_status', ['request' => $request]) ?></div></td><td><?= $decide('regularization', $request) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
<form method="post" action="<?= hr_url("$area/requests/new") ?>" class="panel">
  <?= csrf() ?>
  <h2>Enter leave for an employee</h2>
  <p class="text-secondary">For example after a phone call. It is approved at once.</p>
  <div class="row g-3">
    <?= choice('employee_id', 'Employee', ['' => 'Please choose'] + array_combine(array_column($employees, 'id'), array_map(static fn (array $row): string => "{$row['name']} ({$row['code']})", $employees)), '', 'col-12') ?>
    <?= view('attendance/leave_fields') ?>
    <div class="col-12"><button class="btn btn-primary">Save leave</button></div>
  </div>
</form>
