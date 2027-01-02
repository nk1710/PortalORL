<?php
use Attendance\Services\Selfies;
use MedCare\Clock;
$places = implode(', ', array_map(static fn (array $office): string => "{$office['name']} ({$office['radius']} m)", $offices));
?>
<div class="page-head"><h1>Mark attendance</h1><span class="text-secondary"><?= e(Clock::displayDate(Clock::today())) ?></span></div>
<form method="post" class="panel punch-panel" data-punch>
  <?= csrf() ?>
  <input type="hidden" name="kind"><input type="hidden" name="latitude"><input type="hidden" name="longitude"><input type="hidden" name="accuracy">
  <div class="punch-buttons">
    <?php foreach (['IN' => 'Punch In', 'OUT' => 'Punch Out'] as $kind => $label): ?>
    <button type="button" class="btn btn-lg <?= $kind === $next ? 'btn-primary' : 'btn-outline-primary' ?>" value="<?= $kind ?>"><?= $label ?></button>
    <?php endforeach ?>
  </div>
  <div class="punch-camera" data-punch-camera hidden>
    <video playsinline muted aria-label="Camera"></video>
    <canvas hidden aria-label="Your selfie"></canvas>
    <input type="file" accept="image/*" capture="user" hidden aria-label="Selfie">
    <div class="d-grid gap-2"><button type="button" class="btn btn-lg btn-primary" data-punch-take>Take selfie</button>
      <button type="button" class="btn btn-outline-secondary" data-punch-cancel>Cancel</button></div>
  </div>
  <p class="mt-3 mb-0" data-punch-message role="status">Your phone asks for your location and the camera. Please allow both.</p>
  <noscript><p class="text-danger">Please switch on JavaScript in your browser.</p></noscript>
  <p class="form-text mb-0">At one of these places it is saved as Office and counts at once: <?= e($places) ?>. Everywhere else it is saved as Remote and counts when <?= e($decider) ?> has approved it. Your location and the camera are only used when you press a button. Your supervisor and the admins see the selfie, and it is deleted after <?= Selfies::KEEP_DAYS ?> days.</p>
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
