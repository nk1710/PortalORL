<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?></title>
  <link rel="icon" href="<?= asset('img/icon.ico') ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
</head>
<body>
<div class="auth-card">
  <img src="<?= asset('img/logo.png') ?>" alt="ORL International Hospital">
  <div class="panel">
    <h1 class="mb-2"><?= e($title) ?></h1>
    <p><?= e($message) ?></p>
    <a class="btn btn-primary" href="/">Go to start page</a>
  </div>
</div>
</body>
</html>
