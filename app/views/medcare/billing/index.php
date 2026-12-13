<div class="page-head"><h1>Bills</h1><a class="btn btn-primary" href="<?= url('/billing/new') ?>">New bill</a></div>
<div class="panel">
  <form class="row g-2 mb-3">
    <div class="col-md-7"><input class="form-control" type="search" name="q" value="<?= e($text) ?>" maxlength="100" placeholder="Search by bill number, customer name or phone" aria-label="Search"></div>
    <div class="col-md-3"><select class="form-select" name="view" aria-label="Filter" data-submit>
      <option value="">All bills</option><option value="due"<?= selected($due_only) ?>>With amount due</option></select></div>
    <div class="col-md-2"><button class="btn btn-outline-primary w-100">Search</button></div>
  </form>
  <?php if ($page->items): ?><?= view('medcare/billing/table', ['bills' => $page->items, 'show_customer' => true]) ?><?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No bills found.</p><?php endif ?>
</div>
