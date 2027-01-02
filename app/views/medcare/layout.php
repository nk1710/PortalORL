<?php
use MedCare\App;
use MedCare\Branches;
use MedCare\Web;

// [label, address, who sees it, the regex on branch-relative path that marks the entry as active]
$navigation = [
    ['Dashboard', '/', true, '^/$'],
    ['Billing', '/billing/new', true, '^/billing'],
    ['Bill requests', '/requests', true, '^/requests'],
    ['Medicines', '/medicines', true, '^/medicines(?!/changes)'],
    ['Medicine changes', '/medicines/changes', Web::isManager(), '^/medicines/changes'],
    ['Purchases', '/purchases', true, '^/purchases'],
    ['Customers', '/customers', true, '^/customers'],
    ['Expenses', '/expenses', true, '^/expenses'],
    ['Bank deposits', '/bank-deposits', true, '^/bank-deposits'],
    ['Reports', '/reports', true, '^/reports'],
    ['Expired stock', '/expired-stock', Web::isAdmin(), '^/expired-stock'],
    ['Excel import', '/import', Web::isAdmin(), '^/import'],
    ['Users', '/admin/users', Web::isAdmin(), '^/admin/users'],
    ['Audit log', '/admin/audit', Web::isAdmin(), '^/admin/audit'],
    ['Admin settings', '/admin', Web::isAdmin(), '^/admin$'],
];
$user = Web::user();
$branchSlug = Branches::current();
$branchLabel = Branches::label();
$brand = Branches::brand();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e(Web::csrfToken()) ?>">
  <title><?= e($title) ?> · <?= e($branchLabel) ?> · <?= App::NAME ?></title>
  <link rel="icon" href="<?= asset("img/$brand/icon.ico") ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
  <script src="<?= asset('vendor/bootstrap.bundle.min.js') ?>" defer></script>
  <script src="<?= asset('js/app.js') ?>" defer></script>
</head>
<body<?= $user ? '' : ' class="portal-page"' ?>>
<?php if ($user): ?>
  <header class="topbar no-print d-lg-none">
    <button class="btn btn-outline-primary" type="button" data-bs-toggle="offcanvas" data-bs-target="#menu" aria-controls="menu">Menu</button>
    <span class="branch-pill"><?= e($branchLabel) ?></span>
    <img src="<?= asset("img/$brand/logo.png") ?>" alt="<?= e($store['store_name']) ?>">
  </header>
  <div class="layout">
    <aside class="sidebar offcanvas-lg offcanvas-start" id="menu" tabindex="-1" aria-label="Menu">
      <div class="brand">
        <img src="<?= asset("img/$brand/logo.png") ?>" alt="<?= e($store['store_name']) ?>">
        <button class="btn-close d-lg-none" type="button" data-bs-dismiss="offcanvas" data-bs-target="#menu" aria-label="Close"></button>
      </div>
      <div class="branch-bar">
        <?php if (Web::isAdmin()): ?>
          <div class="branch-switch" role="group" aria-label="Switch branch">
            <?php foreach (Branches::ALL as $slug => $label): ?>
              <a href="<?= e(branch_url($slug)) ?>"<?= $slug === $branchSlug ? ' class="active" aria-current="true"' : '' ?>><?= e($label) ?></a>
            <?php endforeach ?>
          </div>
        <?php else: ?>
          <span class="branch-pill"><?= e($branchLabel) ?> branch</span>
        <?php endif ?>
      </div>
      <nav aria-label="Main">
        <?php foreach ($navigation as [$label, $address, $isVisible, $active]): if (!$isVisible) { continue; } ?>
          <a href="<?= url($address) ?>"<?= preg_match("#$active#", App::currentPath()) ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?><?php
            if ($address === '/requests'): ?> <span class="badge text-bg-danger" id="pending"<?= $pending ? '' : ' hidden' ?>><?= $pending ?></span><?php endif ?></a>
        <?php endforeach ?>
      </nav>
      <div class="account">
        <div><strong><?= e($user['username']) ?></strong> (<?= words($user['role']) ?>)</div>
        <form method="post" action="<?= url('/logout') ?>" class="mt-2">
          <?= csrf() ?>
          <button class="btn btn-sm btn-outline-secondary">Log out</button>
        </form>
        <div class="mt-2"><a href="/medcare">Change branch</a> · <a href="/">All services</a></div>
        <div class="text-secondary"><?= App::NAME . ' ' . App::VERSION ?></div>
      </div>
    </aside>
    <main>
      <?= view('medcare/messages') ?>
      <?= $content ?>
    </main>
  </div>
  <div class="alerts no-print" id="alerts" role="status" hidden data-url="<?= url('/alerts') ?>"></div>
  <script src="<?= asset('js/alerts.js') ?>" defer></script>
<?php else: ?>
  <div class="portal-photo is-small" aria-hidden="true"></div>
  <div class="portal"><div class="auth-card">
    <img src="<?= asset("img/$brand/logo.png") ?>" alt="<?= e($store['store_name']) ?>">
    <?= view('medcare/messages') ?>
    <?= $content ?>
    <p class="text-center"><a href="/medcare">Choose branch</a> · <a href="/">All services</a></p>
  </div></div>
<?php endif ?>
</body>
</html>
