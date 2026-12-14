<?php use Attendance\Month; ?>
<div class="page-head"><h1>Payslips</h1></div>
<div class="panel">
  <?php if (!$slips): ?><p class="empty">No payslips yet. They are shown here when the salary of a month is final.</p><?php else: ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Month</th><th class="num">Paid days</th><th class="num">Earnings</th><th class="num">Deductions</th><th class="num">Net salary</th><th></th></tr></thead>
    <?php foreach ($slips as $slip): ?>
    <tr><td><?= e(Month::name($slip['month'])) ?></td><td class="num"><?= days($slip['paid_halves']) ?> / <?= days($slip['total_halves']) ?></td>
      <td class="num"><?= money($slip['earnings']) ?></td><td class="num"><?= money($slip['deductions']) ?></td><td class="num"><strong><?= money($slip['net']) ?></strong></td>
      <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= hr_url("/my/payslips/{$slip['id']}") ?>">Download PDF</a></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>
