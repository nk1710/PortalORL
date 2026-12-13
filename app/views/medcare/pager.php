<?php use MedCare\Page; ?>
<?php if ($page->count > 1): ?>
<nav class="d-flex justify-content-between align-items-center mt-3 no-print" aria-label="Pages">
  <span class="text-secondary"><?= $page->total ?> rows, page <?= $page->number ?> of <?= $page->count ?></span>
  <span class="text-nowrap">
    <?php if ($page->number > 1): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(Page::url($page->number - 1)) ?>">Previous</a><?php endif ?>
    <?php if ($page->number < $page->count): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(Page::url($page->number + 1)) ?>">Next</a><?php endif ?>
  </span>
</nav>
<?php endif ?>
