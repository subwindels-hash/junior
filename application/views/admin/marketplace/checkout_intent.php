<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>
<div class="card mb-4">
  <h2 class="card-title">Checkout evidence</h2>
  <p class="muted">This is not an order or proof of payment. Reconcile the linked deposit, wallet credit and any existing orders before taking action. Do not request another payment.</p>
  <dl><dt>Reference</dt><dd class="mono"><?=htmlspecialchars((string)$intent->public_id)?></dd>
  <dt>Customer ID</dt><dd><?=(int)$intent->user_id?></dd>
  <dt>Created (UTC)</dt><dd><?=htmlspecialchars((string)$intent->created_at)?></dd>
  <dt>Quoted total</dt><dd><?=marvy_money($intent->total_base, $intent->base_currency)?></dd>
  <dt>Payment method</dt><dd><?=htmlspecialchars((string)$intent->payment_method_code)?></dd></dl>
</div>
<?php if (!$snapshot): ?>
<div class="alert alert-danger">The recorded snapshot could not be verified. Do not use it for reconciliation.</div>
<?php else: ?>
<div class="card mb-4"><h3 class="card-title">Recorded items</h3><table class="table"><thead><tr><th>Item</th><th>Type</th><th>Quantity</th><th>Quoted line total</th></tr></thead><tbody>
<?php foreach (($snapshot['lines'] ?? array()) as $line): ?><tr><td><?=htmlspecialchars((string)($line['title'] ?? ''))?><div class="text-xs mono"><?=htmlspecialchars((string)($line['listing_public_id'] ?? ''))?></div></td><td><?=htmlspecialchars((string)($line['type'] ?? ''))?></td><td><?=(int)($line['quantity'] ?? 0)?></td><td><?=marvy_money($line['line_total'] ?? 0, $intent->base_currency)?></td></tr><?php endforeach; ?>
</tbody></table><p class="muted text-sm">Discount: <?=marvy_money($snapshot['discount'] ?? 0, $intent->base_currency)?> · Shipping: <?=marvy_money($snapshot['shipping_cost'] ?? 0, $intent->base_currency)?></p></div>
<?php if (!empty($snapshot['shipping_address'])): $address = $snapshot['shipping_address']; ?>
<div class="card mb-4"><h3 class="card-title">Address recorded at checkout</h3><p><?=htmlspecialchars((string)($address['full_name'] ?? ''))?><br><?=htmlspecialchars((string)($address['phone'] ?? ''))?><br><?=htmlspecialchars((string)($address['line1'] ?? ''))?><br><?=htmlspecialchars((string)($address['line2'] ?? ''))?><br><?=htmlspecialchars((string)($address['city'] ?? ''))?> <?=htmlspecialchars((string)($address['state'] ?? ''))?> <?=htmlspecialchars((string)($address['postal_code'] ?? ''))?><br><?=htmlspecialchars((string)($address['country_code'] ?? ''))?></p></div>
<?php endif; endif; ?>
<a class="btn btn-ghost" href="<?=site_url('admin/marketplace?tab=checkout-intents')?>">Back to checkout evidence</a>
