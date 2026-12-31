<?php
use Attendance\Month;
use MedCare\Clock;
?>
<div class="page-head"><div><h1><?= e($advance['name']) ?></h1><span class="text-secondary"><?= e("{$advance['code']} · {$advance['department']}") ?></span></div>
  <a class="btn btn-outline-primary" href="<?= hr_url('/admin/advances') ?>">Advance register</a></div>
<form method="post" class="panel"><?= csrf() ?>
  <h2>Advance of <?= show_date($advance['day']) ?></h2>
  <p>Deducted <strong><?= money($advance['deducted']) ?></strong>, left <strong><?= money($advance['left']) ?></strong>. <span class="text-secondary">Entered by <?= e($advance['username']) ?>.</span></p>
  <div class="row g-3"><?= view('attendance/admin/advance_fields', ['advance' => $advance, 'today' => Clock::today()]) ?>
    <div class="col-12"><button class="btn btn-primary">Save</button></div></div></form>
<div class="panel"><h2>Deducted from the salaries</h2>
  <?php if (!$deductions): ?><p class="empty">Nothing yet.</p><?php else: ?>
  <table class="table mb-0"><thead><tr><th>Month</th><th>Status</th><th class="num">Advance</th></tr></thead>
    <?php foreach ($deductions as $row): ?>
    <tr><td><a href="<?= hr_url("/admin/payslips/{$row['id']}") ?>"><?= e(Month::name($row['month'])) ?></a></td><td><?= $row['status'] === 'FINAL' ? 'Final' : 'Draft' ?></td><td class="num"><?= money($row['advance']) ?></td></tr>
    <?php endforeach ?></table>
  <p class="form-text mb-0">All advances of this employee together.</p><?php endif ?></div>
<form method="post" action="<?= hr_url("/admin/advances/{$advance['id']}/delete") ?>" data-confirm="Delete this advance? Drafts of the salary no longer deduct it."><?= csrf() ?><button class="btn btn-outline-danger">Delete advance</button></form>
