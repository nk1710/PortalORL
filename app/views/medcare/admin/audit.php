<?php
$list = static function (array $values): string {
    $html = '';
    foreach ($values as $key => $value) {
        $text = match (true) {
            $value === null => '-',
            is_bool($value) => $value ? 'yes' : 'no',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
            default => (string) $value,
        };
        $html .= '<li>' . e(str_replace('_', ' ', (string) $key)) . ': ' . e($text) . '</li>';
    }
    return "<ul class=\"list-unstyled change-list\">$html</ul>";
};
?>
<div class="page-head"><h1>Audit log</h1></div>
<div class="panel">
  <?= view('medcare/search_form', ['text' => $text, 'placeholder' => $placeholder ?? 'Search by user, action, medicine or reason']) ?>
  <?php if ($page->items): ?>
  <div class="table-responsive"><table class="table"><thead><tr><th>Date</th><th>User</th><th>Action</th><th>Old value</th><th>New value</th><th>Reason</th></tr></thead>
    <?php foreach ($page->items as $entry): ?><tr><td class="text-nowrap"><?= show_datetime($entry['created_at']) ?></td><td><?= e($entry['username']) ?></td>
      <td><?= words($entry['action']) ?><div class="small text-secondary"><?= e(str_replace('_', ' ', $entry['entity']) . ' ' . $entry['entity_id']) ?></div></td>
      <td><?= $list($entry['old']) ?></td><td><?= $list($entry['new']) ?></td><td><?= e($entry['reason']) ?></td></tr><?php endforeach ?>
  </table></div>
  <?= view('medcare/pager', ['page' => $page]) ?>
  <?php else: ?><p class="empty">No entries found.</p><?php endif ?>
</div>
