<?php defined('BASEPATH') OR exit('No direct script access allowed');
$csrf = '<input type="hidden" name="'.htmlspecialchars($this->security->get_csrf_token_name()).'" value="'.htmlspecialchars($this->security->get_csrf_hash()).'">';
?>
<div class="row justify-between mb-4"><a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/marketplace/orders')?>">← My purchases</a><div class="row" style="gap:.4rem"><a class="btn btn-secondary btn-sm" href="<?=site_url('dashboard/marketplace/orders/'.$order->public_id.'/receipt')?>">Receipt</a><span class="badge badge-default"><?=htmlspecialchars($order->status)?></span></div></div>
<div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(260px,1fr);gap:1rem">
<div>
  <div class="card mb-4">
    <h2 class="card-title"><?=htmlspecialchars((string)$order->listing_title)?></h2>
    <dl class="text-sm" style="display:grid;grid-template-columns:10rem 1fr;gap:.6rem"><dt class="muted">Purchase order</dt><dd class="mono"><strong><?=htmlspecialchars((string)($order->po_number ?: $order->public_id))?></strong></dd><dt class="muted">Order</dt><dd class="mono"><?=htmlspecialchars($order->public_id)?></dd><dt class="muted">Buyer</dt><dd><?=htmlspecialchars((string)$order->buyer_username)?></dd><dt class="muted">Quantity</dt><dd><?=(int)$order->quantity?></dd><dt class="muted">Unit price</dt><dd><?=marvy_money($order->unit_price, $order->currency ?? marvy_base_currency())?></dd><?php if (bccomp((string)($order->shipping_cost ?? '0'), '0', 8) > 0): ?><dt class="muted">Shipping</dt><dd><?=marvy_money($order->shipping_cost, $order->currency ?? marvy_base_currency())?></dd><?php endif; ?><dt class="muted">Gross</dt><dd><?=marvy_money($order->gross_amount, $order->currency ?? marvy_base_currency())?></dd><dt class="muted">Ordered</dt><dd><?=htmlspecialchars($order->created_at)?></dd><?php if ($order->delivered_at): ?><dt class="muted">Delivered</dt><dd><?=htmlspecialchars($order->delivered_at)?></dd><?php endif; ?><?php if ($order->release_due_at): ?><dt class="muted">Auto-release</dt><dd><?=htmlspecialchars($order->release_due_at)?> UTC</dd><?php endif; ?></dl>
  </div>
  <?php $this->load->view('partials/order_status_axes', array(
      'order' => $order, 'payment_status' => $payment_status, 'fulfilment_status' => $fulfilment_status)); ?>
  <?php if ($order->status === 'ON_HOLD'): ?>
  <div class="alert alert-warning mb-4"><strong>Order on hold.</strong> Staff are reviewing this order<?=!empty($hold_reason) ? ': '.nl2br(htmlspecialchars($hold_reason)) : '.'?> Nothing has been charged or refunded extra — you will be notified the moment it moves.</div>
  <?php endif; ?>
  <?php if (!empty($digital)): ?>
  <div class="card mb-4">
    <h3 class="card-title">Your digital purchase</h3>
    <?php foreach ($digital as $d): $is_external = !empty($d->download_url); ?>
    <div class="mb-3">
      <div class="text-sm"><strong><?=htmlspecialchars((string)$order->listing_title)?></strong></div>
      <?php if (!empty($d->revoked)): ?>
      <p class="muted text-sm mb-0">This download was revoked<?=!empty($d->revoked_reason) ? ': '.htmlspecialchars((string)$d->revoked_reason) : '.'?></p>
      <?php else: ?>
      <div class="muted text-sm mb-2">
        <?php if ($is_external): ?>
        <span class="mono"><?=htmlspecialchars(parse_url((string)$d->download_url, PHP_URL_HOST) ?: 'external')?></span> · External download link · <a href="<?=site_url('dashboard/downloads/'.$d->public_id)?>">View download details</a>
        <?php else: ?>
        <?= (int)$d->download_count ?> download(s) · Available
        <?php endif; ?>
      </div>
      <form method="post" action="<?=site_url('dashboard/downloads/'.$d->public_id.'/link')?>" class="mb-0">
        <?=$csrf?>
        <button class="btn btn-primary btn-sm" type="submit"><?=$is_external ? 'Open download' : 'Download'?></button>
      </form>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <p class="text-xs muted mb-0">Also available any time under <a href="<?=site_url('dashboard/downloads')?>">My Downloads</a>.</p>
  </div>
  <?php elseif (((string)$order->product_type) === 'DIGITAL'): ?>
  <div class="card mb-4">
    <h3 class="card-title">Your digital purchase</h3>
    <p class="muted text-sm mb-0">Your digital delivery is being prepared. It will appear here and under <a href="<?=site_url('dashboard/downloads')?>">My Downloads</a> as soon as it is ready.</p>
  </div>
  <?php endif; ?>
  <?php if ($order->delivery_encrypted): ?>
  <div class="card mb-4"><h3 class="card-title">Secure delivery</h3>
    <?php if ($plain !== null): ?><pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f8fafc;padding:1rem;border-radius:.5rem"><?=htmlspecialchars($plain)?></pre><p class="text-xs muted">This access was recorded. Copy what you need before leaving this page.</p>
    <?php else: ?><p class="muted text-sm">Delivery is encrypted. Opening it is recorded for dispute safety.</p><form method="post" action="<?=site_url('dashboard/marketplace/orders/'.$order->public_id.'/reveal')?>"><?=$csrf?><button class="btn btn-secondary" type="submit">Open delivery</button></form><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($shipment): ?>
  <div class="card mb-4">
    <h3 class="card-title">Shipment</h3>
    <?php if ($shipment->destination_invalid || !$shipment->destination): ?><p class="alert alert-danger">The recorded shipping address is unavailable. Please contact support.</p>
    <?php else: $address = $shipment->destination; ?>
    <?php if ($shipment->destination_legacy): ?><p class="alert alert-warning">This older shipment shows the currently saved address, which may differ from the address originally submitted. Contact support to confirm.</p><?php endif; ?>
    <p class="text-sm"><strong>Delivery address</strong><br><?=htmlspecialchars((string)$address->full_name)?><br><?=htmlspecialchars((string)$address->phone)?><br><?=htmlspecialchars((string)$address->line1)?><?php if (!empty($address->line2)): ?>, <?=htmlspecialchars((string)$address->line2)?><?php endif; ?><br><?=htmlspecialchars((string)$address->city)?><?php if (!empty($address->state)): ?>, <?=htmlspecialchars((string)$address->state)?><?php endif; ?> <?=htmlspecialchars((string)($address->postal_code ?? ''))?><br><?=htmlspecialchars((string)$address->country_code)?></p><?php if (!empty($address->delivery_instructions)): ?><p class="text-sm"><strong>Delivery instructions:</strong><br><?=nl2br(htmlspecialchars((string)$address->delivery_instructions))?></p><?php endif; ?><?php endif; ?>
    <dl class="text-sm" style="display:grid;grid-template-columns:10rem 1fr;gap:.6rem">
      <dt class="muted">Status</dt><dd><strong><?=htmlspecialchars($shipment->status)?></strong></dd>
      <?php if ($shipment->carrier): ?><dt class="muted">Carrier</dt><dd><?=htmlspecialchars($shipment->carrier)?></dd><?php endif; ?>
      <?php if ($shipment->tracking_number): ?><dt class="muted">Tracking</dt><dd class="mono"><?=htmlspecialchars($shipment->tracking_number)?></dd><?php endif; ?>
      <?php if ($shipment->tracking_url): ?><dt class="muted">Tracking link</dt><dd><a href="<?=htmlspecialchars($shipment->tracking_url)?>" rel="noopener noreferrer" target="_blank">Open carrier tracking</a></dd><?php endif; ?>
      <?php if ($shipment->shipped_at): ?><dt class="muted">Shipped</dt><dd><?=htmlspecialchars($shipment->shipped_at)?> UTC</dd><?php endif; ?>
      <?php if (!empty($shipment->estimated_delivery_date)): ?><dt class="muted">Estimated delivery</dt><dd><?=htmlspecialchars((string)$shipment->estimated_delivery_date)?></dd><?php endif; ?>
      <?php if ($shipment->delivered_at): ?><dt class="muted">Delivered</dt><dd><?=htmlspecialchars($shipment->delivered_at)?> UTC</dd><?php endif; ?>
    </dl>
    <?php if ($shipment->status === 'RETURNED'): ?><p class="alert alert-warning mt-3 mb-0">This shipment was returned to fulfilment. Escrow is frozen while staff review it.</p><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($order->status === 'DISPUTED'): ?><div class="alert alert-warning"><strong>Dispute:</strong> <?=htmlspecialchars((string)$order->dispute_reason)?><br>Escrow is frozen until an administrator resolves it.</div><?php endif; ?>
  <div class="card"><h3 class="card-title">Timeline</h3><?php foreach ($events as $event): ?><div class="text-sm mb-2"><strong><?=htmlspecialchars($event->event_type)?></strong> <span class="muted"><?=htmlspecialchars($event->created_at)?><?=($event->from_status ? ' · '.$event->from_status.' → '.$event->to_status : '')?></span></div><?php endforeach; ?></div>
</div>
<aside>
  <?php if ($is_buyer && $order->status === 'DELIVERED'): ?><div class="card mb-4"><h3 class="card-title">Review delivery</h3><form method="post" action="<?=site_url('dashboard/marketplace/orders/'.$order->public_id.'/accept')?>" class="mb-3"><?=$csrf?><button class="btn btn-primary" type="submit">Accept and release payment</button></form><form method="post" action="<?=site_url('dashboard/marketplace/orders/'.$order->public_id.'/dispute')?>"><?=$csrf?><label class="label">Problem with delivery</label><textarea class="textarea mb-2" name="reason" minlength="10" maxlength="1000" required></textarea><button class="btn btn-secondary" type="submit">Open dispute</button></form></div><?php endif; ?>
  <div class="card"><h3 class="card-title">Escrow</h3><?php if ($order->status === 'COMPLETED'): ?><p class="text-sm">Payment of <?=marvy_money($order->gross_amount, $order->currency ?? marvy_base_currency())?> was settled as platform revenue.</p><?php elseif ($order->status === 'REFUNDED'): ?><p class="text-sm">Your <?=marvy_money($order->gross_amount, $order->currency ?? marvy_base_currency())?> payment was refunded to your wallet.</p><?php else: ?><p class="text-sm muted">Payment of <?=marvy_money($order->gross_amount, $order->currency ?? marvy_base_currency())?> is secured until this order is resolved.</p><?php endif; ?></div>
</aside>
</div>
