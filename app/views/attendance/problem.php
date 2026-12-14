<div class="panel">
  <h1 class="mb-2"><?= e($title) ?></h1>
  <?php foreach ($messages as $message): ?><p><?= e($message) ?></p><?php endforeach ?>
  <a class="btn btn-primary" href="<?= hr_url('/') ?>">To the start page</a>
</div>
