<?php use MedCare\Clock; ?>
<div class="page-head"><h1>Holidays</h1></div>
<div class="panel">
  <?php if (!$holidays): ?><p class="empty">The list of holidays is not entered yet.</p><?php else: ?>
  <table class="table mb-0"><thead><tr><th>Date</th><th>Day</th><th>Holiday</th></tr></thead>
    <?php foreach ($holidays as $holiday): ?>
    <tr<?= $holiday['day'] < Clock::today() ? ' class="text-secondary"' : '' ?>><td><?= show_date($holiday['day']) ?></td>
      <td><?= e((new DateTimeImmutable($holiday['day']))->format('l')) ?></td><td><?= e($holiday['name']) ?></td></tr>
    <?php endforeach ?></table>
  <?php endif ?>
</div>
