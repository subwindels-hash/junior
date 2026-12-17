<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="row justify-between mb-4" style="flex-wrap:wrap;gap:.5rem">
  <h2 class="card-title mb-0">My purchases</h2>
  <a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/marketplace')?>">Browse marketplace</a>
</div>
<div class="row mb-4" style="gap:.35rem;flex-wrap:wrap">
  <a class="btn btn-sm <?=empty($filter_status) ? 'btn-primary' : 'btn-ghost'?>" href="<?=site_url('dashboard/marketplace/orders')?>">All</a>
  <?php foreach ($known_statuses as $chip): if ($chip === 'PARTIALLY_REFUNDED') continue; ?>
  <a class="btn btn-sm <?=$filter_status === $chip ? 'btn-primary' : 'btn-ghost'?>" href="<?=site_url('dashboard/marketplace/orders?status='.$chip)?>"><?=htmlspecialchars($chip)?></a>
  <?php endforeach; ?>
</div>
<div class="card">
<?php if (empty($orders)): ?><p class="muted">No marketplace purchases<?=!empty($filter_status) ? ' with status '.htmlspecialchars($filter_status) : ''?> yet.</p>
<?php else: ?><div class="overflow-x-auto"><table class="table"><thead><tr><th>Purchase order</th><th>Listing</th><th>Qty</th><th class="text-right">Amount</th><th>Payment</th><th>Status</th><th>Created</th></tr></thead><tbody>
<?php foreach ($orders as $order): $pay = \Marketplace_order_model::payment_status($order); ?><tr><td><a class="mono text-xs" href="<?=site_url('dashboard/marketplace/orders/'.$order->public_id)?>"><?=htmlspecialchars((string)($order->po_number ?: $order->public_id))?></a><div class="text-xs muted mono"><?=htmlspecialchars($order->public_id)?></div></td><td><?=htmlspecialchars((string)$order->listing_title)?></td><td><?=(int)$order->quantity?></td><td class="text-right mono"><?=marvy_money($order->gross_amount, $order->currency ?? marvy_base_currency())?></td><td><span class="badge <?=$pay === 'PAID' ? 'badge-success' : (in_array($pay, array('UNPAID', 'FAILED'), true) ? 'badge-danger' : 'badge-default')?>"><?=htmlspecialchars($pay)?></span></td><td><span class="badge <?=$order->status === 'ON_HOLD' ? 'badge-warning' : 'badge-default'?>"><?=htmlspecialchars($order->status)?></span></td><td class="text-xs muted"><?=htmlspecialchars($order->created_at)?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</div>
