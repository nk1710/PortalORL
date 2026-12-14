<?php
use MedCare\Clock;
use MedCare\Services\Reports;
use MedCare\Units;

$cell = static fn (mixed $value, string $kind): string => $value === null ? '–' : e(match ($kind) {
    'money' => Units::formatMoney($value),
    'date' => Clock::displayDate($value),
    'month' => Clock::displayMonth($value),
    'rate' => Units::formatRate($value) . '%',
    'percent' => "$value%",
    default => $value,
});
$isRed = static fn (string $key, mixed $value): bool
    => (in_array($key, ['profit', 'margin', 'cash_left'], true) && (float) $value < 0) || $value === 'Expired';
$period = ($report['uses_dates'] ? ['start' => $start, 'end' => $end] : []) + ['mode' => $mode];
?>
<div class="page-head"><h1>Reports</h1></div>
<div class="panel no-print d-flex align-items-end gap-3 flex-wrap">
  <form action="<?= url('/reports') ?>">
    <label class="form-label" for="report">Report</label>
    <select class="form-select" id="report" name="report" data-submit>
      <?php foreach (Reports::GROUPS as $group => $keys): ?><optgroup label="<?= e($group) ?>">
        <?php foreach ($keys as $key): ?><option value="<?= e($key) ?>"<?= selected($key === $name) ?>><?= e($reports[$key]['title']) ?></option><?php endforeach ?>
      </optgroup><?php endforeach ?>
    </select>
  </form>
  <?php if ($report['uses_dates']): ?>
  <form class="d-flex align-items-end gap-2 flex-wrap">
    <div><label class="form-label" for="start">From</label><input class="form-control" type="date" id="start" name="start" value="<?= e($start) ?>" required></div>
    <div><label class="form-label" for="end">To</label><input class="form-control" type="date" id="end" name="end" value="<?= e($end) ?>" required></div>
    <?php if ($report['modes']): ?><div><label class="form-label" for="mode">Mode</label><select class="form-select" id="mode" name="mode" data-submit>
      <option value="">All</option><?php foreach ($report['modes'] as $item): ?><option<?= selected($item === $mode) ?>><?= e($item) ?></option><?php endforeach ?></select></div><?php endif ?>
    <button class="btn btn-outline-primary">Show</button>
  </form>
  <?php endif ?>
  <div class="d-flex gap-2">
    <a class="btn btn-primary" href="<?= e(url("/reports/$name/export", ['format' => 'pdf'] + $period)) ?>">PDF</a>
    <a class="btn btn-outline-primary" href="<?= e(url("/reports/$name/export", ['format' => 'excel'] + $period)) ?>">Excel</a>
    <a class="btn btn-outline-primary" href="<?= e(url("/reports/$name/export", ['format' => 'csv'] + $period)) ?>">CSV</a>
  </div>
</div>
<?php if ($chart): ?>
<div class="panel">
  <h2>Net sales and profit (₹)</h2>
  <div class="chart-box"><canvas id="chart" data-values="<?= e(json_encode($chart)) ?>" role="img" aria-label="Net sales and profit per period. The table below has the same values."></canvas></div>
</div>
<?php endif ?>
<div class="panel">
  <h2><?= e($report['title']) ?></h2>
  <?php if ($page->items): ?>
  <div class="table-responsive">
  <table class="table<?= count($report['columns']) > 8 ? ' wide-table' : '' ?>">
    <thead><tr><?php foreach ($report['columns'] as $column): ?><th<?= $column['numeric'] ? ' class="num"' : '' ?>><?= e($column['label']) ?></th><?php endforeach ?></tr></thead>
    <?php foreach ($page->items as $row): ?><tr><?php foreach ($report['columns'] as $column): $value = $row[$column['key']] ?? null; ?>
      <td class="<?= ($column['numeric'] ? 'num' : '') . ($isRed($column['key'], $value) ? ' text-danger' : '') ?>"><?= $cell($value, $column['kind']) ?></td><?php endforeach ?></tr><?php endforeach ?>
    <?php if ($totals): ?><tr class="fw-semibold"><?php foreach ($report['columns'] as $column): ?><td class="<?= $column['numeric'] ? 'num' : '' ?>"><?php
      if ($column['key'] === $report['label_key']) {
          echo e($report['total_label']);
      } elseif (array_key_exists($column['key'], $totals)) {
          echo $cell($totals[$column['key']], $column['kind']);
      } ?></td><?php endforeach ?></tr><?php endif ?>
  </table>
  </div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No data for this report.</p><?php endif ?>
  <?php if ($report['note']): ?><p class="small text-secondary mt-3 mb-0"><?= e($report['note']) ?></p><?php endif ?>
  <?php if ($without_cost): ?><p class="small text-danger mb-0">Sales of <?= money($without_cost) ?> are not part of the profit, because the purchase price of these medicines is missing.
    <a href="<?= url('/medicines', ['view' => 'incomplete']) ?>">Show medicines with missing details</a></p><?php endif ?>
  <?php if ($write_off_cost): ?><p class="small text-secondary mb-0">Expired stock written off in this period: <?= money($write_off_cost) ?>. This is not deducted above.</p><?php endif ?>
</div>
<?php if ($chart): ?>
<script src="<?= asset('vendor/chart.umd.js') ?>" defer></script>
<script src="<?= asset('js/report_chart.js') ?>" defer></script>
<?php endif ?>
