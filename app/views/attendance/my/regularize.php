<?php
use MedCare\Clock;
use Portal\Request;
$time = static fn (?string $value): string => $value ? substr($value, 11) : '';
?>
<div class="page-head"><h1>Regularize attendance</h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p class="text-secondary">Use this when a punch is missing or wrong. Your supervisor or the admin checks it. For a night shift, enter the day on which it started.</p>
  <?php if ($result): ?><p>Now saved for <?= show_date($day) ?>: in <strong><?= e($time($result['in']) ?: '–') ?></strong>, out <strong><?= e($time($result['out']) ?: '–') ?></strong>
    <?= view('attendance/day_status', ['result' => $result]) ?></p><?php endif ?>
  <div class="row g-3">
    <?= field('day', 'Day', $day, ['type' => 'date', 'required' => true, 'max' => Clock::today(), 'width' => 'col-md-4']) ?>
    <?= field('in_time', 'Right in time', Request::form('in_time', $time($result['in'] ?? null)), ['type' => 'time', 'required' => true, 'width' => 'col-6 col-md-4']) ?>
    <?= field('out_time', 'Right out time', Request::form('out_time', $time($result['out'] ?? null)), ['type' => 'time', 'required' => true, 'width' => 'col-6 col-md-4']) ?>
    <?= field('reason', 'Reason', Request::form('reason'), ['required' => true, 'maxlength' => 300, 'width' => 'col-12', 'placeholder' => 'For example: the machine did not read my finger']) ?>
    <div class="col-12"><button class="btn btn-primary">Send request</button></div>
  </div>
</form>
<div class="panel">
  <h2>My requests</h2>
  <?php if (!$requests): ?><p class="empty">No requests yet.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Day</th><th>In</th><th>Out</th><th>Reason</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($requests as $request): ?>
    <tr><td class="text-nowrap"><?= show_date($request['day']) ?></td><td><?= e($request['in_time']) ?></td><td><?= e($request['out_time']) ?></td>
      <td><?= e($request['reason']) ?></td><td><?= view('attendance/request_status', ['request' => $request]) ?></td>
      <td class="text-end"><?php if ($request['status'] === 'PENDING'): ?><form method="post" action="<?= hr_url("/my/regularize/{$request['id']}/cancel") ?>"><?= csrf() ?>
        <button class="btn btn-sm btn-outline-secondary">Cancel</button></form><?php endif ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
