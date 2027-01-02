<?php
use MedCare\Services\Products;
use MedCare\Units;
use MedCare\Web;
use Portal\Request;

$posted = Request::method() === 'POST';
// Staff add medicines themselves, but their changes of a saved one have to be approved.
$isRequest = $product && !Web::isManager();
/** What the user typed, or else the saved value. */
$value = static fn (string $name, mixed $saved): string => $posted ? Request::form($name) : (string) $saved;
$price = static function (string $name, string $label) use ($product, $value, $unknown_prices, $isRequest): string {
    $saved = Units::rupees($product[$name] ?? null);
    if ($isRequest && $name === 'mrp' && $product['mrp']) {
        return field($name, $label, $saved, ['type' => 'number', 'width' => 'col-md-3', 'disabled' => true,
            'help' => 'Only a manager or an admin can change the MRP.']);
    }
    // Only fields with a saved value to compare with ask for the PIN.
    return field($name, $label, $value($name, $saved), ['type' => 'number', 'width' => 'col-md-3', 'min' => '0.01', 'step' => '0.01',
        'data-original' => $product && !in_array($name, $unknown_prices, true) ? $saved : null]);
};
$schedule = $value('schedule_type', $product['schedule_type'] ?? '');
$defaultGst = Units::formatRate($store['default_gst_rate']);
$savedGst = $product ? Units::formatRate($product['gst_rate']) : $defaultGst;
?>
<div class="page-head"><h1><?= e($product ? "Edit {$product['name']}" : 'Add medicine') ?></h1></div>
<?php if ($isRequest): ?>
<div class="alert alert-info"><strong>Your changes are not used at once.</strong> They go to your manager. The medicine really changes only when the manager or an admin approves them.</div>
<?php endif ?>
<?= $product ? view('medcare/medicines/waiting', ['requests' => $requests]) : '' ?>
<form method="post" class="panel"<?= $product ? ' data-protected' : '' ?>>
  <?= csrf() ?>
  <div class="row g-3">
    <?= field('name', 'Medicine name', $value('name', $product['name'] ?? ''), ['required' => true, 'width' => 'col-md-6', 'maxlength' => 200]) ?>
    <?= field('company', 'Company', $value('company', $product['company'] ?? ''), ['maxlength' => 200]) ?>
    <?= field('pack_size', 'Pack size', $value('pack_size', $product['pack_size'] ?? ''), ['width' => 'col-md-2', 'maxlength' => 50, 'placeholder' => '10 tablets']) ?>
    <?= field('units_per_pack', 'Tablets per strip', $value('units_per_pack', $product ? $product['units_per_pack'] ?? Units::guessPackUnits($product['pack_size']) : ''),
        ['type' => 'number', 'width' => 'col-md-3', 'min' => 1, 'max' => Products::MAX_UNITS_PER_PACK, 'step' => 1,
            'help' => 'For selling loose tablets. Syrup or injection: 1. Empty: billing asks for it.']) ?>
    <?= $price('mrp', 'MRP (₹, incl. GST)') ?>
    <?= $price('purchase_price', 'Purchase price (₹, incl. GST)') ?>
    <?= $price('selling_price', 'Selling price (₹, incl. GST)') ?>
    <?= field('gst_rate', 'GST %', $value('gst_rate', $savedGst), ['type' => 'number', 'width' => 'col-md-3', 'min' => 0, 'max' => 100, 'step' => '0.01',
        'placeholder' => "Store default ($defaultGst)", 'data-original' => $product ? $savedGst : null]) ?>
    <div class="col-md-3">
      <label class="form-label" for="schedule_type">Schedule type</label>
      <select class="form-select" id="schedule_type" name="schedule_type">
        <option value="">None</option>
        <?php foreach ($schedules as $name): ?><option<?= selected($name === $schedule) ?>><?= e($name) ?></option><?php endforeach ?>
      </select>
    </div>
    <?= field('reorder_level', 'Low stock level', $value('reorder_level', $product['reorder_level'] ?? ''), ['type' => 'number', 'width' => 'col-md-3', 'min' => 0, 'step' => 1,
        'help' => "Empty: use the store default ({$store['low_stock_level']})"]) ?>
    <?= field('hsn_code', 'HSN code', $value('hsn_code', $product['hsn_code'] ?? ''), ['width' => 'col-md-2', 'inputmode' => 'numeric',
        'pattern' => '[0-9]{4}([0-9]{2}){0,2}', 'title' => '4, 6 or 8 digits']) ?>
    <?= field('unit', 'Unit (UOM)', $value('unit', $product['unit'] ?? 'Unit'), ['width' => 'col-md-2', 'maxlength' => 20]) ?>
    <div class="col-md-2 d-flex align-items-center">
      <div class="form-check"><input class="form-check-input" type="checkbox" id="active" name="active"<?= checked($posted ? Request::has('active') : (bool) ($product['active'] ?? true)) ?>>
        <label class="form-check-label" for="active">Active (can be sold)</label></div>
    </div>
    <div class="col-12"><div id="margin" aria-live="polite"></div>
      <div class="form-text">Prices that are not known can stay empty. Without a selling price, the MRP is charged. Without both, the medicine cannot be sold yet.</div></div>
    <?php if ($product): ?>
    <div class="col-12">
      <div class="form-check"><input class="form-check-input" type="checkbox" id="update_batches" name="update_batches"<?= checked($posted ? Request::has('update_batches') : !$own_prices) ?>>
        <label class="form-check-label" for="update_batches">Also use changed prices for batches now in stock</label>
        <?php if ($own_prices): ?><div class="form-text"><?= $own_prices . ($own_prices === 1 ? ' batch in stock has its' : ' batches in stock have their') ?> own MRP or selling price. If you tick this, a new MRP or selling price replaces it.</div><?php endif ?></div>
    </div>
    <div class="col-12"><?= pin_fields(true, !$isRequest) ?></div>
    <?php endif ?>
    <div class="col-12">
      <button class="btn btn-primary"><?= $isRequest ? 'Send for approval' : 'Save' ?></button>
      <a class="btn btn-outline-secondary" href="<?= url($product ? "/medicines/{$product['id']}" : '/medicines') ?>">Cancel</a>
    </div>
  </div>
</form>
<script src="<?= asset('js/margin.js') ?>" defer></script>
