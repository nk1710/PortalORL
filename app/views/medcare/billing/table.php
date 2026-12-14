<?php /* Table of bills, shared by the bill list and the customer page. */ ?>
<div class="table-responsive"><table class="table table-hover align-middle">
  <thead><tr><th>Bill no.</th><th>Date</th><?php if ($show_customer): ?><th>Customer</th><?php endif ?><th>Payment</th><th class="num">Total</th><th class="num">Due</th><th class="text-end">Download</th></tr></thead>
  <?php foreach ($bills as $bill): ?><tr>
    <td><a href="<?= url("/billing/{$bill['id']}") ?>"><?= e($bill['bill_no']) ?></a><?php if ($bill['cancelled_at']): ?> <span class="badge text-bg-danger">Cancelled</span><?php endif ?></td>
    <td class="text-nowrap"><?= show_datetime($bill['bill_date']) ?></td>
    <?php if ($show_customer): ?><td><?= e($bill['customer_name'] ?: 'Walk-in') ?> <span class="text-secondary"><?= e($bill['customer_phone']) ?></span></td><?php endif ?>
    <td><?= e($bill['payment_mode']) ?></td><td class="num"><?= money($bill['total']) ?></td>
    <td class="num<?= $bill['due'] ? ' text-danger' : '' ?>"><?= money_or_dash($bill['due']) ?></td>
    <td class="text-end text-nowrap">
      <a class="btn btn-sm btn-outline-primary" href="<?= url("/billing/{$bill['id']}/download", ['format' => 'pdf']) ?>">PDF</a>
      <a class="btn btn-sm btn-outline-secondary" href="<?= url("/billing/{$bill['id']}/download", ['format' => 'word']) ?>">Word</a>
    </td></tr><?php endforeach ?>
</table></div>
