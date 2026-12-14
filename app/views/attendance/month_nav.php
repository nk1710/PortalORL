<?php
/** Buttons to the month before and after, keeping the other filters. $address, $month, $query */
use Attendance\Month;
$query ??= [];
$next = Month::add($month, 1);
?>
<div class="month-nav no-print">
  <a class="btn btn-outline-primary" href="<?= e(hr_url($address, ['month' => Month::add($month, -1)] + $query)) ?>" aria-label="Month before">‹</a>
  <strong><?= e(Month::name($month)) ?></strong>
  <?php if ($next <= Month::add(Month::current(), 1)): ?>
  <a class="btn btn-outline-primary" href="<?= e(hr_url($address, ['month' => $next] + $query)) ?>" aria-label="Month after">›</a>
  <?php endif ?>
</div>
