<?php
/** Sums of a month as tiles. $total */
$tiles = ['Days worked' => days($total['worked']), 'Paid leave' => days($total['leave']), 'Days off + holidays' => days($total['off']) . ' + ' . days($total['holidays']),
    'Absent' => days($total['absent']), 'Late' => $total['lates'], 'Paid days' => days($total['paid'])];
?>
<div class="row g-2 mb-3">
  <?php foreach ($tiles as $label => $value): ?>
  <div class="col-4 col-lg-2"><div class="tile"><div class="label"><?= e($label) ?></div><div class="value"><?= e($value) ?></div></div></div>
  <?php endforeach ?>
</div>
