<?php
use MedCare\App;
use MedCare\Web;
use Portal\Request;

// [label, address, admin only, the part of the address that marks the entry as active]
$navigation = [
    ['Dashboard', '/', false, '/medcare$'],
    ['Billing', '/billing/new', false, '/medcare/billing'],
    ['Medicines', '/medicines', false, '/medcare/medicines'],
    ['Customers', '/customers', false, '/medcare/customers'],
    ['Reports', '/reports/sales-by-day', false, '/medcare/reports'],
    ['Purchases', '/purchases', true, '/medcare/purchases'],
    ['Expired stock', '/expired-stock', true, '/medcare/expired-stock'],
    ['Excel import', '/import', true, '/medcare/import'],
    ['Users', '/admin/users', true, '/medcare/admin/users'],
    ['Audit log', '/admin/audit', true, '/medcare/admin/audit'],
    ['Admin settings', '/admin', true, '/medcare/admin$'],
];
$user = Web::user();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e(Web::csrfToken()) ?>">
  <title><?= e($title) ?> · <?= App::NAME ?></title>
  <link rel="icon" href="<?= asset('img/icon.ico') ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
  <script src="<?= asset('vendor/bootstrap.bundle.min.js') ?>" defer></script>
  <script src="<?= asset('js/app.js') ?>" defer></script>
</head>
<body>
<?php if ($user): ?>
  <header class="topbar no-print d-lg-none">
    <button class="btn btn-outline-primary" type="button" data-bs-toggle="offcanvas" data-bs-target="#menu" aria-controls="menu">Menu</button>
    <img src="<?= asset('img/logo.png') ?>" alt="<?= e($store['store_name']) ?>">
  </header>
  <div class="layout">
    <aside class="sidebar offcanvas-lg offcanvas-start" id="menu" tabindex="-1" aria-label="Menu">
      <div class="brand">
        <img src="<?= asset('img/logo.png') ?>" alt="<?= e($store['store_name']) ?>">
        <button class="btn-close d-lg-none" type="button" data-bs-dismiss="offcanvas" data-bs-target="#menu" aria-label="Close"></button>
      </div>
      <nav aria-label="Main">
        <?php foreach ($navigation as [$label, $address, $adminOnly, $active]): if ($adminOnly && !Web::isAdmin()) { continue; } ?>
          <a href="<?= url($address) ?>"<?= preg_match("#^$active#", Request::path()) ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach ?>
      </nav>
      <div class="account">
        <div><strong><?= e($user['username']) ?></strong> (<?= words($user['role']) ?>)</div>
        <form method="post" action="<?= url('/logout') ?>" class="mt-2">
          <?= csrf() ?>
          <button class="btn btn-sm btn-outline-secondary">Log out</button>
        </form>
        <div class="mt-2"><a href="/">All services</a></div>
        <div class="text-secondary"><?= App::NAME . ' ' . App::VERSION ?></div>
      </div>
    </aside>
    <main>
      <?= view('medcare/messages') ?>
      <?= $content ?>
    </main>
  </div>
<?php else: ?>
  <div class="auth-card">
    <img src="<?= asset('img/logo.png') ?>" alt="<?= e($store['store_name']) ?>">
    <?= view('medcare/messages') ?>
    <?= $content ?>
    <p class="text-center"><a href="/">All services</a></p>
  </div>
<?php endif ?>
</body>
</html>
