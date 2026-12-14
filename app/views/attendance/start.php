<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Attendance · ORL International</title>
  <link rel="icon" href="<?= asset('img/icon.ico') ?>">
  <link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
  <link rel="stylesheet" href="<?= asset('css/medcare.css') ?>">
</head>
<body class="portal-page">
<div class="portal-photo" aria-hidden="true"></div>
<div class="portal">
  <img class="portal-logo" src="<?= asset('img/logo.png') ?>" alt="ORL International">
  <h1>Attendance &amp; salary</h1>
  <p class="text-secondary">Choose how you want to log in.</p>
  <div class="portal-choices">
    <a class="portal-card" href="<?= hr_url('/login') ?>">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 20.5a7.5 7.5 0 0 1 15 0"/></svg>
      <span class="portal-name">Employee</span>
      <span>My attendance, leave, holidays and payslips</span>
      <span class="portal-go">Open</span>
    </a>
    <a class="portal-card" href="<?= hr_url('/admin/login') ?>">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7.5 3v5.5c0 4.5-3 7.8-7.5 9.5-4.500-1.700-7.500-5-7.500-9.500V6zM9 12l2.200 2.200L15.500 10"/></svg>
      <span class="portal-name">Admin</span>
      <span>Attendance of everybody, approvals and salary</span>
      <span class="portal-go">Open</span>
    </a>
  </div>
  <p class="mt-4"><a href="/">All services</a></p>
</div>
</body>
</html>
