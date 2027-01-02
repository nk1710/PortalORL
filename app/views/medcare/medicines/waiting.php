<?php
use MedCare\Services\MedicineRequests;
?>
<?php if ($requests): ?>
<div class="alert alert-warning"><strong>Waiting for approval, not changed yet</strong>
  <?php foreach ($requests as $request): ?><div><?= e($request['username']) ?>: <?= e(implode(', ', MedicineRequests::describe($request['data'], $request['batch_no']))) ?></div><?php endforeach ?>
  <a href="<?= url('/requests/medicines') ?>">Show requests</a></div>
<?php endif ?>
