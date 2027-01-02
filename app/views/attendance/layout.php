<?php
use Attendance\App;
use Attendance\Web;

// [label, address, the regex on the address that marks the entry as active, what waits there]
$waiting = Web::waiting();
$navigation = Web::isAdmin() ? [
    ['Dashboard', '/admin', '^/admin$'],
    ['Attendance', '/admin/attendance', '^/admin/attendance'],
    ['Phone attendance', '/admin/punches', '^/admin/punches', $waiting['punches']],
    ['Requests', '/admin/requests', '^/admin/requests', $waiting['requests']],
    ['Leave register', '/admin/leave', '^/admin/leave'],
    ['Import punches', '/admin/import', '^/admin/import'],
    ['Roster', '/admin/roster', '^/admin/roster'],
    ['Salary', '/admin/salary', '^/admin/(salary|payslips)'],
    ['Advance register', '/admin/advances', '^/admin/advances'],
    ['Employees', '/admin/employees', '^/admin/employees'],
    ['Supervisors', '/admin/supervisors', '^/admin/supervisors'],
    ['Master data', '/admin/master', '^/admin/(master|documents)'],
    ['Holidays', '/admin/holidays', '^/admin/holidays'],
    ['Departments & shifts', '/admin/shifts', '^/admin/shifts'],
    ['Settings', '/admin/settings', '^/admin/settings'],
    ['Admins', '/admin/admins', '^/admin/admins'],
    ['Audit log', '/admin/audit', '^/admin/audit'],
] : [
    ...(Web::isSupervisor() ? [
        ['My team', '/team', '^/team$'],
        ['Team check-ins', '/team/punches', '^/team/punches', $waiting['punches']],
        ['Team requests', '/team/requests', '^/team/requests', $waiting['requests']],
        ['Team attendance', '/team/attendance', '^/team/attendance'],
    ] : []),
    ['Home', '/my', '^/my$'],
    ['Mark attendance', '/my/mark', '^/my/mark'],
    ['My attendance', '/my/attendance', '^/my/attendance'],
    ['Regularize', '/my/regularize', '^/my/regularize'],
    ['Leave', '/my/leave', '^/my/leave'],
    ['Holidays', '/my/holidays', '^/my/holidays'],
    ['Payslips', '/my/payslips', '^/my/payslips'],
    ['My details', '/my/profile', '^/my/profile'],
    ['Change password', '/my/password', '^/my/password'],
];
$user = Web::user();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> · <?= e(App::NAME) ?></title>
  <link rel="icon" href="<?= asset('img/icon.ico') ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/attendance.css') ?>">
  <script src="<?= asset('vendor/bootstrap.bundle.min.js') ?>" defer></script>
  <script src="<?= asset('js/app.js') ?>" defer></script>
  <script src="<?= asset('js/attendance.js') ?>" defer></script>
</head>
<body<?= $user ? '' : ' class="portal-page"' ?>>
<?php if ($user): ?>
  <header class="topbar no-print d-lg-none">
    <button class="btn btn-outline-primary" type="button" data-bs-toggle="offcanvas" data-bs-target="#menu" aria-controls="menu">Menu</button>
    <span class="branch-pill"><?= Web::isAdmin() ? 'Admin' : (Web::isSupervisor() ? 'Supervisor' : 'Employee') ?></span>
    <img src="<?= asset('img/logo.png') ?>" alt="ORL International">
  </header>
  <div class="layout">
    <aside class="sidebar offcanvas-lg offcanvas-start" id="menu" tabindex="-1" aria-label="Menu">
      <div class="brand">
        <img src="<?= asset('img/logo.png') ?>" alt="ORL International">
        <button class="btn-close d-lg-none" type="button" data-bs-dismiss="offcanvas" data-bs-target="#menu" aria-label="Close"></button>
      </div>
      <div class="branch-bar"><span class="branch-pill"><?= Web::isAdmin() ? 'Admin portal' : 'Employee portal' ?></span></div>
      <nav aria-label="Main">
        <?php foreach ($navigation as $entry): [$label, $address, $active] = $entry; ?>
          <a href="<?= hr_url($address) ?>"<?= preg_match("#$active#", App::currentPath()) ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?><?php if ($entry[3] ?? 0): ?> <span class="badge text-bg-danger" title="Waiting for you"><?= $entry[3] ?></span><?php endif ?></a>
        <?php endforeach ?>
      </nav>
      <div class="account">
        <div><strong><?= e(Web::isAdmin() ? $user['username'] : $user['name']) ?></strong><?= Web::isAdmin() ? '' : ' (' . e($user['code']) . ')' ?></div>
        <form method="post" action="<?= hr_url('/logout') ?>" class="mt-2">
          <?= csrf() ?>
          <button class="btn btn-sm btn-outline-secondary">Log out</button>
        </form>
        <div class="mt-2"><a href="/">All services</a></div>
      </div>
    </aside>
    <main>
      <?= view('medcare/messages') ?>
      <?= $content ?>
    </main>
  </div>
<?php else: ?>
  <div class="portal-photo is-small" aria-hidden="true"></div>
  <div class="portal"><div class="auth-card">
    <img src="<?= asset('img/logo.png') ?>" alt="ORL International">
    <?= view('medcare/messages') ?>
    <?= $content ?>
    <p class="text-center"><a href="/">All services</a></p>
  </div></div>
<?php endif ?>
</body>
</html>
