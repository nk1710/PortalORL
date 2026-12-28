<?php use MedCare\Clock; ?>
<div class="page-head"><h1>Mark attendance</h1><span class="text-secondary"><?= e(Clock::displayDate(Clock::today())) ?></span></div>
<form method="post" class="panel punch-panel" data-punch>
  <?= csrf() ?>
  <input type="hidden" name="kind"><input type="hidden" name="latitude"><input type="hidden" name="longitude"><input type="hidden" name="accuracy">
  <div class="punch-buttons">
    <?php foreach (['IN' => 'Punch In', 'OUT' => 'Punch Out'] as $kind => $label): ?>
    <button type="button" class="btn btn-lg <?= $kind === $next ? 'btn-primary' : 'btn-outline-primary' ?>" value="<?= $kind ?>"><?= $label ?></button>
    <?php endforeach ?>
  </div>
  <p class="mt-3 mb-0" data-punch-message role="status">Your phone asks for your location. Please allow it.</p>
  <noscript><p class="text-danger">Please switch on JavaScript in your browser.</p></noscript>
  <p class="form-text mb-0">Within <?= e($settings['office_radius']) ?> m of <?= e($settings['office_name']) ?> it is saved as Office and counts at once. Everywhere else it is saved as Remote and counts when the admin has approved it. Your location is only read when you press a button.</p>
</form>
<div class="panel"><h2>My last 30 days</h2>
  <?php if (!$punches): ?><p class="empty">Nothing is marked yet.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Time</th><th>Place</th><th>Status</th></tr></thead>
    <?php foreach ($punches as $punch): ?>
    <tr><td class="text-nowrap"><?= show_datetime($punch['at']) ?></td><td><?= view('attendance/punch_place', ['punch' => $punch]) ?></td>
      <td><?= view('attendance/request_status', ['request' => $punch]) ?></td></tr>
    <?php endforeach ?></table></div>
  <?php endif ?>
</div>
