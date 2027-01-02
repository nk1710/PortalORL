<?php
use Attendance\Month;
use MedCare\Clock;
$sum = static fn (string $day, string ...$statuses): int => array_sum(array_intersect_key($counts[$day], array_flip($statuses)));
$waiting = count($leaves) + count($corrections);
?>
<div class="page-head"><h1>Dashboard</h1><span class="text-secondary"><?= e((new DateTimeImmutable($today))->format('l, d F Y')) ?></span></div>
<?php if (!$employees): ?>
<div class="panel"><h2>Start here</h2>
  <ol class="mb-0">
    <li>Check the <a href="<?= hr_url('/admin/shifts') ?>">departments and shifts</a> and the <a href="<?= hr_url('/admin/settings') ?>">rules for leave and salary</a>.</li>
    <li>Add the employees <a href="<?= hr_url('/admin/employees/new') ?>">one by one</a> or <a href="<?= hr_url('/admin/employees/import') ?>">from an Excel list</a>.</li>
    <li>Enter the <a href="<?= hr_url('/admin/holidays') ?>">holidays</a>.</li>
    <li><a href="<?= hr_url('/admin/import') ?>">Import the punches</a> of the biometric machine.</li>
  </ol></div>
<?php endif ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Employees</div><div class="value"><?= $employees ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Present yesterday</div><div class="value"><?= $sum($yesterday, 'P', 'HD', 'IN', 'MP', 'HP', 'WP') ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Absent yesterday</div><div class="value"><?= $sum($yesterday, 'A') ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">On leave today</div><div class="value"><?= $sum($today, 'L', 'HL', 'U') ?></div></div></div>
</div>
<div class="row g-3">
  <div class="col-lg-7">
    <div class="panel">
      <div class="d-flex justify-content-between"><h2>Requests waiting</h2><a href="<?= hr_url('/admin/requests') ?>">All requests</a></div>
      <?php if (!$waiting): ?><p class="empty">Nothing is waiting for you.</p><?php else: ?>
      <div class="table-responsive"><table class="table mb-0">
        <?php foreach (array_slice($leaves, 0, 6) as $leave): ?>
        <tr><td><?= e($leave['name']) ?></td><td>Leave, <?= days($leave['halves']) ?> day(s)</td><td class="text-nowrap"><?= show_date($leave['from_day']) ?></td></tr>
        <?php endforeach ?>
        <?php foreach (array_slice($corrections, 0, 6) as $correction): ?>
        <tr><td><?= e($correction['name']) ?></td><td>Regularize <?= e("{$correction['in_time']}–{$correction['out_time']}") ?></td><td class="text-nowrap"><?= show_date($correction['day']) ?></td></tr>
        <?php endforeach ?>
      </table></div>
      <a class="btn btn-primary mt-3" href="<?= hr_url('/admin/requests') ?>">Decide <?= $waiting ?> request(s)</a>
      <?php endif ?>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="panel">
      <h2>To do</h2>
      <ul class="mb-0">
        <?php if ($remote): ?><li><strong><?= $remote ?> remote punch(es)</strong> wait for approval. <a href="<?= hr_url('/admin/punches') ?>">Phone attendance</a></li><?php endif ?>
        <li><?= $lastPunch ? 'Punches are imported until <strong>' . e(Clock::displayDatetime($lastPunch)) . '</strong>.' : 'No punches are imported yet.' ?> <a href="<?= hr_url('/admin/import') ?>">Import</a></li>
        <?php if ($withoutDevice): ?><li><?= $withoutDevice ?> employee(s) have no biometric ID. <a href="<?= hr_url('/admin/employees') ?>">Employees</a></li><?php endif ?>
        <?php if ($withoutSupervisor): ?><li><?= $withoutSupervisor ?> employee(s) have no supervisor, so only the admins decide about them. <a href="<?= hr_url('/admin/supervisors') ?>">Supervisors</a></li><?php endif ?>
        <?php if ($withoutLogin): ?><li><?= $withoutLogin ?> employee(s) have no login. <a href="<?= hr_url('/admin/employees') ?>">Employees</a></li><?php endif ?>
        <li><?= $month ? 'Salary of ' . e(Month::name($month['month'])) . ': ' . ($month['status'] === 'FINAL' ? 'final' : 'draft') . ', ' . money($month['net']) : 'No salary is calculated yet.' ?> <a href="<?= hr_url('/admin/salary') ?>">Salary</a></li>
      </ul>
    </div>
    <div class="panel"><h2>Next holidays</h2>
      <?php if (!$holidays): ?><p class="empty">None in the next 60 days.</p><?php else: ?>
      <table class="table mb-0"><?php foreach ($holidays as $holiday): ?><tr><td><?= show_date($holiday['day']) ?></td><td><?= e($holiday['name']) ?></td></tr><?php endforeach ?></table><?php endif ?>
    </div>
  </div>
</div>
