<?php
/** Branch and department filter that reloads the page. $branch, $department, $departments, $hidden (name => value), $all */
use Attendance\Branches;
?>
<form method="get" class="filters no-print">
  <?php foreach ($hidden as $name => $value): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>"><?php endforeach ?>
  <select class="form-select" name="branch" data-submit aria-label="Branch"><option value="">All branches</option>
    <?php foreach (Branches::ALL as $slug => $label): ?><option value="<?= e($slug) ?>"<?= selected($slug === $branch) ?>><?= e($label) ?></option><?php endforeach ?></select>
  <select class="form-select" name="department" data-submit aria-label="Department"><?php if ($all ?? true): ?><option value="">All departments</option><?php endif ?>
    <?php foreach ($departments as $id => $label): ?><option value="<?= $id ?>"<?= selected($id === $department) ?>><?= e($label) ?></option><?php endforeach ?></select>
</form>
