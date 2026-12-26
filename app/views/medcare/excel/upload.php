<?php
use MedCare\Branches;
use MedCare\Services\ImportRows;

$others = array_map(ImportRows::label(...), array_diff(array_keys(ImportRows::FIELDS), [ImportRows::REQUIRED]));
?>
<div class="page-head"><h1>Excel import</h1></div>
<form method="post" enctype="multipart/form-data" class="panel">
  <?= csrf() ?>
  <label class="form-label required" for="file">Excel or CSV file (.xlsx, .xls or .csv, up to <?= $max_megabytes ?> MB)</label>
  <input class="form-control mb-3" id="file" name="file" type="file" accept=".xlsx,.xls,.csv" required>
  <label class="form-label required" for="branch">Which branch is this medicine in?</label>
  <select class="form-select" id="branch" name="branch" required>
    <option value="">Choose the branch</option>
    <?php foreach (Branches::ALL as $slug => $label): ?><option value="<?= e($slug) ?>"><?= e($label) ?></option><?php endforeach ?>
  </select>
  <p class="form-text mb-3">The stock is added only to this branch. Use a separate file for each branch.</p>
  <button class="btn btn-primary">Upload and map columns</button>
</form>
<div class="panel">
  <h2>How the file is read</h2>
  <ul class="mb-0">
    <li>The first sheet is used. Only <?= e(ImportRows::label(ImportRows::REQUIRED)) ?> is required.
      Other columns: <?= e(implode(', ', $others)) ?>.</li>
    <li>Blank cells stay blank. You can fill in a missing price or expiry date later; Medicines → Missing details lists them.
      For a medicine that already exists, a blank cell changes nothing.</li>
    <li>Without a selling price the MRP is charged. Without GST, the store default of <?= rate($store['default_gst_rate']) ?>% is used.
      Stock without any price or without an expiry date cannot be sold until that is filled in.</li>
    <li>Quantity is the stock you have now. If a batch already exists, its stock is corrected to this number,
      so importing the same file twice does not double the stock.</li>
    <li>“90183990 (2.5%+2.5%)” is read as HSN and 5% GST, and “13 + {3}” as 13 full packs and 3 loose tablets.</li>
  </ul>
</div>
