<?php
use Attendance\Services\Days;
$isIn = static fn (?array $result): bool => $result !== null && $result['in'] !== null;
$status = array_count_values(array_map(static fn (?array $result): string => $result['status'] ?? '', $results));
$time = static fn (?string $value): string => $value ? substr($value, 11) : '–';
?>
<div class="page-head"><h1>My team</h1><span class="text-secondary"><?= e((new DateTimeImmutable($today))->format('l, d F Y')) ?></span></div>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">People in my team</div><div class="value"><?= count($members) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Came today</div><div class="value"><?= count(array_filter($results, $isIn)) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">On leave today</div><div class="value"><?= ($status['L'] ?? 0) + ($status['HL'] ?? 0) + ($status['U'] ?? 0) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Waiting for me</div><div class="value"><?= array_sum($waiting) ?></div></div></div>
</div>
<?php if (array_sum($waiting)): ?>
<div class="alert alert-warning py-2 d-flex flex-wrap gap-2 align-items-center">
  <?php if ($waiting['punches']): ?><a class="btn btn-sm btn-primary" href="<?= hr_url('/team/punches') ?>">Decide <?= $waiting['punches'] ?> check-in(s)</a><?php endif ?>
  <?php if ($waiting['requests']): ?><a class="btn btn-sm btn-primary" href="<?= hr_url('/team/requests') ?>">Decide <?= $waiting['requests'] ?> request(s)</a><?php endif ?>
</div>
<?php endif ?>
<div class="panel"><h2>Today</h2>
  <div class="table-responsive"><table class="table align-middle mb-0 stack">
    <thead><tr><th>Employee</th><th>In</th><th>Out</th><th>Status</th><th>Mobile</th><th></th></tr></thead>
    <?php foreach ($members as $employee): $result = $results[$employee['id']]; ?>
    <tr><td><a href="<?= hr_url("/team/attendance/{$employee['id']}") ?>"><?= e($employee['name']) ?></a><div class="small text-secondary"><?= e(implode(' · ', array_filter([$employee['code'], $employee['department']]))) ?></div></td>
      <td data-label="In"><?= e($time($result['in'] ?? null)) ?></td><td data-label="Out"><?= e($time($result['out'] ?? null)) ?></td>
      <td data-label="Status"><?= $result !== null && isset(Days::LABELS[$result['status']]) ? view('attendance/day_status', ['result' => $result]) : '<span class="text-secondary">Not yet</span>' ?></td>
      <td class="text-nowrap" data-label="Mobile"><?= $employee['phone'] !== '' ? '<a href="tel:' . e($employee['phone']) . '">' . e($employee['phone']) . '</a>' : '–' ?></td>
      <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= hr_url("/team/attendance/{$employee['id']}") ?>">Attendance</a></td></tr>
    <?php endforeach ?>
  </table></div>
</div>
