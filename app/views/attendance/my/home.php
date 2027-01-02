<?php
use Attendance\Month;
use Attendance\Services\Shifts;
use Attendance\Web;
use MedCare\Clock;
$today = $week[Clock::today()] ?? null;
?>
<div class="page-head">
  <div><h1>Welcome, <?= e($employee['name']) ?></h1>
    <span class="text-secondary"><?= e(implode(' · ', array_filter([$employee['code'], $employee['designation'], $employee['department'], "Requests go to $supervisor"]))) ?></span></div>
  <div class="d-flex gap-2 flex-wrap"><a class="btn btn-primary" href="<?= hr_url('/my/mark') ?>">Mark attendance</a>
    <a class="btn btn-outline-primary" href="<?= hr_url('/my/leave') ?>">Apply for leave</a>
    <a class="btn btn-outline-primary" href="<?= hr_url('/my/regularize') ?>">Regularize</a></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Today in</div><div class="value"><?= $today && $today['in'] ? e(substr($today['in'], 11)) : '–' ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Days worked in <?= e(Month::name($month)) ?></div><div class="value"><?= days($total['worked']) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Paid leave left</div><div class="value"><?= days($balance) ?></div></div></div>
  <div class="col-6 col-lg-3"><div class="tile"><div class="label">Requests waiting</div><div class="value"><?= $open ?></div></div></div>
</div>
<?php if (Web::user()['must_change_password']): ?>
<div class="alert alert-warning py-2">Your password is still your first name, so others can log in as you. <a href="<?= hr_url('/my/password') ?>">Choose your own password</a> to see your payslips and bank details.</div>
<?php endif ?>
<?php if ($unpaid): ?>
<div class="alert alert-warning py-2"><?= $unpaid ?> day(s) of this month have only one punch. <a href="<?= hr_url('/my/attendance') ?>">See the days</a> and send a request, otherwise they count as absent.</div>
<?php endif ?>
<div class="row g-3">
  <div class="col-lg-7"><div class="panel">
    <h2>My next days</h2>
    <table class="table mb-0"><thead><tr><th>Day</th><th>Shift</th></tr></thead>
      <?php foreach ($week as $day => $result): ?>
      <tr><td><?= e((new DateTimeImmutable($day))->format('D, d M')) ?></td>
        <td><?php if ($result['holiday'] !== ''): ?>Holiday: <?= e($result['holiday']) ?>
          <?php elseif ($result['is_off']): ?>Day off
          <?php else: ?><?= $result['shift'] ? e(Shifts::label($result['shift'])) : '<span class="text-secondary">Not planned yet</span>' ?><?php endif ?></td></tr>
      <?php endforeach ?>
    </table>
  </div></div>
  <div class="col-lg-5"><div class="panel">
    <h2>Next holidays</h2>
    <?php if (!$holidays): ?><p class="empty">No holidays in the next months.</p><?php else: ?>
    <table class="table mb-0"><?php foreach ($holidays as $holiday): ?>
      <tr><td><?= show_date($holiday['day']) ?></td><td><?= e($holiday['name']) ?></td></tr><?php endforeach ?></table>
    <?php endif ?>
  </div></div>
</div>
