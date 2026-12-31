<?php
use Attendance\Month;
use Attendance\Services\Leaves;
?>
<div class="page-head"><h1>Leave</h1></div>
<div class="row g-3 mb-3">
  <div class="col-sm-5 col-lg-3"><div class="tile"><div class="label">Paid leave left</div><div class="value"><?= days($balance) ?> days</div></div></div>
  <div class="col-sm-7 col-lg-9"><div class="tile text-secondary">You get <?= days($settings['leave_per_month']) ?> days of paid leave per month<?= $eligible > Month::current()
      ? ', starting in <strong>' . e(Month::name($eligible)) . '</strong>' : '' ?>. Days off and holidays do not use up your leave.<?= $settings['leave_adjusts'] ? ' Absent days without a request use up the leave that is left.' : '' ?></div></div>
</div>
<form method="post" class="panel">
  <?= csrf() ?>
  <h2>Apply for leave</h2>
  <div class="row g-3"><?= view('attendance/leave_fields') ?>
    <div class="col-12"><button class="btn btn-primary">Send request</button></div></div>
</form>
<div class="panel">
  <h2>My requests</h2>
  <?php if (!$requests): ?><p class="empty">No requests yet.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>From</th><th>To</th><th class="num">Days</th><th>Kind</th><th>Reason</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($requests as $request): ?>
    <tr><td class="text-nowrap"><?= show_date($request['from_day']) ?></td><td class="text-nowrap"><?= show_date($request['to_day']) ?></td><td class="num"><?= days($request['halves']) ?></td>
      <td><?= e(Leaves::KINDS[$request['kind']]) ?></td><td><?= e($request['reason']) ?></td><td><?= view('attendance/request_status', ['request' => $request]) ?></td>
      <td class="text-end"><?php if ($request['status'] === 'PENDING'): ?><form method="post" action="<?= hr_url("/my/leave/{$request['id']}/cancel") ?>"><?= csrf() ?>
        <button class="btn btn-sm btn-outline-secondary">Cancel</button></form><?php endif ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
