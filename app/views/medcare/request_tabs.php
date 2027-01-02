<?php
// Head of the pages with requests. A number tells how many of them wait for a decision.
$tabs = ['/requests' => ['Bills', $waiting['bills']], '/requests/medicines' => ['Medicines', $waiting['medicines']]];
?>
<div class="page-head"><h1>Requests</h1></div>
<ul class="nav nav-tabs mb-3">
  <?php foreach ($tabs as $address => [$label, $count]): ?>
  <li class="nav-item"><a class="nav-link<?= $address === $active ? ' active" aria-current="page' : '' ?>" href="<?= url($address) ?>"><?= e($label) ?>
    <?php if ($count): ?><span class="badge text-bg-danger"><?= $count ?></span><?php endif ?></a></li>
  <?php endforeach ?>
</ul>
