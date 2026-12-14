<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Staff portal · ORL International</title>
  <link rel="icon" href="<?= asset('img/icon.ico') ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
</head>
<body class="portal-page">
<div class="portal-photo" aria-hidden="true"></div>
<div class="portal">
  <img class="portal-logo" src="<?= asset('img/logo.png') ?>" alt="ORL International">
  <h1>Staff portal</h1>
  <p class="text-secondary">Choose what you want to open.</p>
  <div class="portal-choices">
    <?php if (!Portal\Kernel::isAttendanceOpen()): ?>
    <div class="portal-card is-disabled" aria-disabled="true">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3v3M17 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM9 14.5l2 2 4-4"/></svg>
      <span class="portal-name">Attendance</span>
      <span>Attendance, leave, holidays and payslips</span>
      <span class="badge text-bg-light border">Coming soon</span>
    </div>
    <?php else: ?>
    <a class="portal-card" href="/attendance">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3v3M17 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM9 14.5l2 2 4-4"/></svg>
      <span class="portal-name">Attendance</span>
      <span>Attendance, leave, holidays and payslips</span>
      <span class="portal-go">Open</span>
    </a>
    <?php endif ?>
    <a class="portal-card" href="/medcare">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.5 20.5a5 5 0 0 1-7-7l7-7a5 5 0 0 1 7 7zM7 10l7 7M18 15v6M15 18h6"/></svg>
      <span class="portal-name">Pharmacy (MedCare)</span>
      <span>Palwal, Arjun Nagar &amp; CR Park · Medicines, billing and stock</span>
      <span class="portal-go">Open</span>
    </a>
  </div>
</div>
</body>
</html>
