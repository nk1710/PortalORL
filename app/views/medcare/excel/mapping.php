<?php
use MedCare\Branches;
use MedCare\Services\ImportRows;

$boxes = ['sale' => 'Selling price in the file is without GST', 'purchase' => 'Purchase price in the file is without GST'];
?>
<div class="page-head"><h1>Map columns · <?= e(Branches::label()) ?></h1></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <p>Choose which column of <strong><?= e($file_name) ?></strong> holds each value. <?= count($sheet->rows) ?> data rows found.
    Your choice is remembered for the next upload.</p>
  <p>Known columns are already chosen. Leave a field at <strong>Not in file</strong> if your file has no such column.</p>
  <div class="table-responsive"><table class="table align-middle" id="mapping" data-first-row="<?= e(json_encode($first_row, JSON_UNESCAPED_UNICODE)) ?>">
    <thead><tr><th>Field</th><th>Column in the file</th><th>First value</th></tr></thead>
    <?php foreach (ImportRows::FIELDS as $key => [$label]): $required = $key === ImportRows::REQUIRED; ?>
    <tr>
      <td><label class="form-label mb-0<?= $required ? ' required' : '' ?>" for="<?= e($key) ?>"><?= e($label) ?></label></td>
      <td><select class="form-select" id="<?= e($key) ?>" name="<?= e($key) ?>"<?= $required ? ' required' : '' ?>>
        <option value="">Not in file</option>
        <?php foreach ($sheet->headers as $index => $header): ?><option value="<?= $index ?>"<?= selected(($mapping[$key] ?? null) === $index) ?>><?= e($header) ?></option><?php endforeach ?>
      </select></td>
      <td class="text-secondary"></td>
    </tr>
    <?php endforeach ?>
  </table></div>
  <h2 class="mt-4">Prices without GST</h2>
  <p class="text-secondary">This app stores all prices with GST. Tick a box if that price in the file does not include GST, and the GST is added.
    The boxes are already set to what fits the file.</p>
  <?php foreach ($boxes as $key => $label): ?>
  <div class="form-check"><input class="form-check-input" type="checkbox" id="<?= $key ?>_without_gst" name="<?= $key ?>_without_gst"<?= checked($basis[$key]) ?>>
    <label class="form-check-label" for="<?= $key ?>_without_gst"><?= e($label) ?></label></div>
  <?php endforeach ?>
  <button class="btn btn-primary mt-3">Show preview</button>
  <a class="btn btn-outline-secondary mt-3" href="<?= url('/import') ?>">Back</a>
</form>
<script src="<?= asset('js/mapping.js') ?>" defer></script>
