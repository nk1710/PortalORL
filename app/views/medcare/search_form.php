<?php /* Search box of a list. */ ?>
<form class="row g-2 mb-3">
  <div class="col-md-10"><input class="form-control" type="search" name="q" value="<?= e($text) ?>" maxlength="100" placeholder="<?= e($placeholder) ?>" aria-label="Search"></div>
  <div class="col-md-2"><button class="btn btn-outline-primary w-100">Search</button></div>
</form>
