<?php
use MedCare\Units;

$pin = ['type' => 'password', 'required' => true, 'inputmode' => 'numeric', 'autocomplete' => 'off'];
?>
<div class="page-head"><h1>Admin settings</h1></div>

<form method="post" action="<?= url('/admin/store') ?>" class="panel">
  <?= csrf() ?>
  <h2>Store details</h2>
  <div class="row g-3">
    <?= field('store_name', 'Store name', $store['store_name'], ['required' => true, 'width' => 'col-md-6', 'maxlength' => 200,
        'help' => 'The heading on bills is always ' . MedCare\Branches::company() . '. Phone and address below are printed at the bottom of bills.']) ?>
    <?= field('store_phone', 'Phone', $store['store_phone'], ['type' => 'tel', 'width' => 'col-md-3', 'maxlength' => 20]) ?>
    <?= field('gst_number', 'GST number', $store['gst_number'], ['width' => 'col-md-3', 'minlength' => 15, 'maxlength' => 15]) ?>
    <?= field('store_address', 'Address', $store['store_address'], ['width' => 'col-md-6', 'maxlength' => 300]) ?>
    <?= field('default_gst_rate', 'Default GST % for new medicines', Units::formatRate($store['default_gst_rate']), ['type' => 'number', 'required' => true, 'width' => 'col-md-3', 'min' => 0, 'max' => 100, 'step' => '0.01']) ?>
    <?= field('low_stock_level', 'Default low stock level', $store['low_stock_level'], ['type' => 'number', 'required' => true, 'width' => 'col-md-3', 'min' => 0, 'step' => 1]) ?>
    <?= field('bill_discount_rate', 'Discount on every bill (%)', Units::formatRate($store['bill_discount_rate']), ['type' => 'number', 'required' => true, 'width' => 'col-md-3', 'min' => 0, 'max' => 100, 'step' => '0.01', 'help' => 'Already filled in on new bills.']) ?>
    <div class="col-md-6 d-flex align-items-center"><div class="form-check"><input class="form-check-input" type="checkbox" id="discount_editable" name="discount_editable"<?= checked($store['discount_editable']) ?>>
      <label class="form-check-label" for="discount_editable">Staff and managers may change the discount on a bill. Without this, only an admin can.</label></div></div>
    <div class="col-12"><button class="btn btn-primary">Save store details</button></div>
  </div>
</form>

<form method="post" action="<?= url('/admin/pin') ?>" class="panel">
  <?= csrf() ?>
  <h2>Change admin PIN</h2>
  <div class="row g-3">
    <?= field('current_pin', 'Current PIN', '', $pin) ?>
    <?= field('new_pin', 'New PIN', '', $pin + ['pattern' => '[0-9]{4,8}', 'title' => '4 to 8 digits']) ?>
    <?= field('new_pin_repeat', 'Repeat new PIN', '', $pin + ['data-match' => 'new_pin']) ?>
    <div class="col-12"><button class="btn btn-primary">Change PIN</button></div>
  </div>
</form>

<div class="panel">
  <h2>Scheduled drugs</h2>
  <form method="post" action="<?= url('/admin/schedules') ?>">
    <?= csrf() ?>
    <p>Tick the schedule types that need a doctor name and a prescription reference on the bill.</p>
    <?php foreach ($schedule_rules as $rule): $type = e($rule['schedule_type']); ?>
    <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="required[]" value="<?= $type ?>"
      id="rule-<?= $type ?>"<?= checked((bool) $rule['requires_prescription']) ?>>
      <label class="form-check-label" for="rule-<?= $type ?>">Schedule <?= $type ?></label></div>
    <?php endforeach ?>
    <div class="mt-3"><button class="btn btn-primary">Save rules</button></div>
  </form>
  <form method="post" action="<?= url('/admin/schedules/new') ?>" class="row g-3 align-items-end mt-2">
    <?= csrf() ?>
    <?= field('name', 'New schedule type', '', ['required' => true, 'width' => 'col-md-3', 'maxlength' => 10, 'pattern' => '[A-Za-z0-9]{1,10}', 'title' => '1 to 10 letters or digits']) ?>
    <div class="col-md-4"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="requires_prescription" name="requires_prescription" checked>
      <label class="form-check-label" for="requires_prescription">Needs doctor and prescription</label></div></div>
    <div class="col-md-3"><button class="btn btn-outline-primary">Add type</button></div>
  </form>
</div>

<div class="panel">
  <h2>Backup</h2>
  <p>A backup is made automatically on every day the website is used. The last 30 are kept.
    Download one regularly and keep it on your own computer, in case something happens to the hosting.</p>
  <form method="post" action="<?= url('/admin/backup') ?>"><?= csrf() ?><button class="btn btn-primary">Back up now</button></form>
  <?php if ($backups): ?>
  <div class="table-responsive backup-list mt-3"><table class="table table-sm mb-0"><thead><tr><th>Date</th><th>Kind</th><th class="num">Size</th><th></th></tr></thead>
    <?php foreach ($backups as $item): ?><tr><td class="text-nowrap"><?= show_datetime($item['created_at']) ?></td><td><?= words(str_replace('-', ' ', $item['kind'])) ?></td>
      <td class="num"><?= number_format($item['size'] / 1024) ?> KB</td><td class="text-end"><a href="<?= url("/admin/backup/{$item['name']}") ?>">Download</a></td></tr><?php endforeach ?>
  </table></div>
  <?php endif ?>
</div>

<form method="post" action="<?= url('/admin/backup/upload') ?>" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <h2>Upload a backup</h2>
  <p>For a backup you downloaded earlier, or one made by the MedStore Manager program on a computer.
    Uploading changes nothing yet. Restore the backup below afterwards.</p>
  <div class="row g-3">
    <div class="col-md-8"><input class="form-control" name="file" type="file" accept=".db" required aria-label="Backup file"></div>
    <div class="col-md-4"><button class="btn btn-outline-primary">Upload backup</button></div>
  </div>
</form>

<form method="post" action="<?= url('/admin/backup/restore') ?>" class="panel" data-confirm="Replace all current data with this backup?">
  <?= csrf() ?>
  <h2>Restore from backup</h2>
  <?php if ($backups): ?>
  <p>All current data is replaced, including users, passwords and the admin PIN. The current data is backed up first.</p>
  <div class="mb-3"><label class="form-label" for="backup">Backup</label>
    <select class="form-select" id="backup" name="backup" required>
      <option value="">Choose a backup</option>
      <?php foreach ($backups as $item): ?><option value="<?= e($item['name']) ?>"><?= show_datetime($item['created_at']) ?>, <?= e(str_replace('-', ' ', $item['kind'])) ?>, <?= number_format($item['size'] / 1024) ?> KB</option><?php endforeach ?>
    </select></div>
  <?= pin_fields() ?>
  <button class="btn btn-danger mt-3">Restore this backup</button>
  <?php else: ?><p class="empty">No backups yet.</p><?php endif ?>
</form>

<?php $branch = MedCare\Branches::label(); ?>
<form method="post" action="<?= url('/admin/empty') ?>" class="panel" data-confirm="Delete all medicines, bills and other data of <?= e($branch) ?>?">
  <?= csrf() ?>
  <h2>Start with an empty pharmacy</h2>
  <p>Deletes everything of <strong><?= e($branch) ?></strong>: medicines, stock, purchases, bills, returns, customers, cash book, bill requests
    and audit log. Users, the PIN, the store details and the schedule rules stay. Other branches do not change.
    The current data is backed up first.</p>
  <p class="text-danger">Bill numbers start again at 1. Do not use this when customers already have real bills of this financial year.</p>
  <div class="row g-3">
    <?= field('branch_name', "Type $branch to confirm", '', ['required' => true, 'autocomplete' => 'off']) ?>
    <?= field('empty_pin', 'Admin PIN', '', $pin) ?>
  </div>
  <button class="btn btn-danger mt-3">Delete all data of <?= e($branch) ?></button>
</form>
