<?php use MedCare\Branches; ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Pharmacy · ORL International Hospital</title>
  <link rel="icon" href="<?= asset('img/icon.ico') ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
</head>
<body>
<div class="portal">
  <img class="portal-logo" src="<?= asset('img/logo.png') ?>" alt="ORL International Hospital">
  <h1>Pharmacy (MedCare)</h1>
  <p class="text-secondary">Choose a branch to open.</p>
  <div class="portal-choices">
    <?php foreach (Branches::ALL as $slug => $label): ?>
    <a class="portal-card" href="<?= e(branch_url($slug)) ?>">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10z"/><circle cx="12" cy="11" r="2.2"/></svg>
      <span class="portal-name"><?= e($label) ?></span>
      <span>ORL International Hospital · <?= e($label) ?></span>
      <span class="portal-go">Open</span>
    </a>
    <?php endforeach ?>
  </div>
  <p class="mt-4"><a href="/">All services</a></p>
</div>
</body>
</html>
