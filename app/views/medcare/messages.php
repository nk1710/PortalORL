<?php foreach (MedCare\Web::takeMessages() as [$kind, $message]): ?>
  <div class="alert alert-<?= e($kind) ?> py-2 no-print" role="alert"><?= e($message) ?></div>
<?php endforeach ?>
