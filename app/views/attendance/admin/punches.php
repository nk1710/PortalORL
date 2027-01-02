<?php
use Attendance\Services\MobilePunches;
use Attendance\Web;
$area = Web::area();
$query = array_filter($filter);
$table = static function (array $punches, string $id) use ($query, $area): void { ?>
<form method="post" action="<?= e(hr_url("$area/punches/decide", $query)) ?>"><?= csrf() ?>
  <div class="table-responsive"><table class="table align-middle stack">
    <thead><tr><th class="is-kept" data-label="Tick all"><input class="form-check-input" type="checkbox" data-tick-all="ids[]" aria-label="All"></th><th>Selfie</th><th>Employee</th><th>Time</th><th>Place</th><th>Status</th></tr></thead>
    <?php foreach ($punches as $punch): ?>
    <tr><td data-label="Tick"><input class="form-check-input" type="checkbox" name="ids[]" value="<?= $punch['id'] ?>" aria-label="<?= e("{$punch['name']}, {$punch['at']}") ?>"></td>
      <td data-label="Selfie"><?php if ($punch['selfie'] !== ''): $photo = hr_url("$area/selfies/{$punch['id']}"); ?><a href="<?= e($photo) ?>" target="_blank"><img class="selfie" src="<?= e($photo) ?>" alt="<?= e("Selfie of {$punch['name']}") ?>" loading="lazy"></a><?php else: ?><span class="text-secondary">–</span><?php endif ?></td>
      <td data-label="Employee"><div><a href="<?= e(hr_url("$area/attendance/{$punch['employee_id']}", ['month' => substr($punch['at'], 0, 7)])) ?>"><?= e($punch['name']) ?></a><div class="small text-secondary"><?= e("{$punch['code']} · {$punch['department']}") ?></div></div></td>
      <td class="text-nowrap" data-label="Time"><?= show_datetime($punch['at']) ?></td><td data-label="Place"><div><?= view('attendance/punch_place', ['punch' => $punch]) ?></div></td>
      <td data-label="Status"><div><?= view('attendance/request_status', ['request' => $punch]) ?></div></td></tr>
    <?php endforeach ?>
  </table></div>
  <div class="d-flex flex-wrap gap-2"><input class="form-control w-auto" name="note" maxlength="300" placeholder="Note (optional)" aria-label="Note" id="<?= $id ?>">
    <button class="btn btn-primary" name="decision" value="approve">Approve ticked</button>
    <button class="btn btn-outline-danger" name="decision" value="reject">Reject ticked</button></div>
</form>
<?php } ?>
<div class="page-head"><h1><?= Web::isAdmin() ? 'Phone attendance' : 'Check-ins of my team' ?></h1><?php if (Web::isAdmin()): ?><a class="btn btn-outline-primary" href="<?= e(hr_url('/admin/punches/export', $query)) ?>">Download Excel</a><?php endif ?></div>
<div class="panel"><h2>Remote, waiting for approval (<?= count($waiting) ?>)</h2>
  <?php if (!$waiting): ?><p class="empty">Nothing is waiting for you.</p><?php else: $table($waiting, 'note_waiting'); endif ?>
</div>
<form method="get" class="filters">
  <input class="form-control" type="date" name="from" value="<?= e($filter['from']) ?>" aria-label="From">
  <input class="form-control" type="date" name="to" value="<?= e($filter['to']) ?>" aria-label="To">
  <select class="form-select" name="place" aria-label="Place"><option value="">Office and remote</option>
    <?php foreach (MobilePunches::PLACES as $key => $label): ?><option value="<?= $key ?>"<?= selected($key === $filter['place']) ?>><?= e($label) ?></option><?php endforeach ?></select>
  <button class="btn btn-outline-primary">Show</button>
</form>
<div class="panel"><h2>All punches of these days</h2>
  <?php if (!$punches): ?><p class="empty">Nobody has marked attendance on the phone.</p><?php else: $table($punches, 'note_all'); endif ?>
  <p class="form-text mb-0">Office means near one of these places: <?= e(implode(', ', array_map(static fn (array $office): string => "{$office['name']} ({$office['radius']} m)", $offices))) ?>.<?php if (Web::isAdmin()): ?> They can be changed in the <a href="<?= hr_url('/admin/settings') ?>#offices">settings</a>.<?php endif ?> A punch that you reject does not count, also when it was at the office. Please look at the selfie.</p>
</div>
