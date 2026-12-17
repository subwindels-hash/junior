<?php defined('BASEPATH') OR exit('No direct script access allowed');
/**
 * Purchase receipt / purchase order for one marketplace order. Plain HTML on
 * purpose: this stack has no PDF engine and may not grow one casually, so
 * the browser's own Print → Save as PDF is the download path. Everything a
 * finance person asks for is here: the PO number, the money split, the
 * payment reference and the three status axes.
 */
$line = bcmul((string) $order->unit_price, (string) $order->quantity, 8);
$shipping = (string) ($order->shipping_cost ?? '0');
$site = function_exists('marvy_site_name') ? marvy_site_name() : 'Windels Social Panel';
?>
<div class="row justify-between mb-4" style="flex-wrap:wrap;gap:.5rem">
  <a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/marketplace/orders/'.$order->public_id)?>">← Back to order</a>
  <button class="btn btn-secondary btn-sm" type="button" onclick="window.print()">Print / Save as PDF</button>
</div>
<div class="card" style="max-width:44rem;margin:0 auto" data-receipt>
  <div class="row justify-between mb-4" style="gap:1rem;align-items:flex-start">
    <div>
      <div style="font-size:1.3rem;font-weight:700"><?=htmlspecialchars($site)?></div>
      <div class="text-xs muted">Marketplace purchase receipt</div>
    </div>
    <div style="text-align:right">
      <div class="text-xs muted">Purchase order</div>
      <div class="mono" style="font-size:1.1rem;font-weight:700"><?=htmlspecialchars((string)($order->po_number ?: $order->public_id))?></div>
    </div>
  </div>
  <?php $this->load->view('partials/order_status_axes', array(
      'order' => $order, 'payment_status' => $payment_status, 'fulfilment_status' => $fulfilment_status)); ?>
  <dl class="text-sm" style="display:grid;grid-template-columns:11rem 1fr;gap:.55rem;margin-bottom:1.25rem">
    <dt class="muted">Order reference</dt><dd class="mono"><?=htmlspecialchars($order->public_id)?></dd>
    <dt class="muted">Payment reference</dt><dd class="mono">TX-<?=htmlspecialchars((string)$order->service_transaction_id)?></dd>
    <dt class="muted">Buyer</dt><dd><?=htmlspecialchars((string)$order->buyer_username)?></dd>
    <dt class="muted">Date</dt><dd><?=htmlspecialchars($order->created_at)?> UTC</dd>
    <?php if ($order->delivered_at): ?><dt class="muted">Delivered</dt><dd><?=htmlspecialchars($order->delivered_at)?> UTC</dd><?php endif; ?>
    <?php if ($order->released_at): ?><dt class="muted">Completed</dt><dd><?=htmlspecialchars($order->released_at)?> UTC</dd><?php endif; ?>
  </dl>
  <table class="table mb-3">
    <thead><tr><th>Item</th><th class="text-right">Unit price</th><th class="text-right">Qty</th><th class="text-right">Line total</th></tr></thead>
    <tbody>
      <tr>
        <td><?=htmlspecialchars((string)$order->listing_title)?></td>
        <td class="text-right mono"><?=marvy_money($order->unit_price, $order->currency ?? marvy_base_currency())?></td>
        <td class="text-right"><?=(int)$order->quantity?></td>
        <td class="text-right mono"><?=marvy_money($line, $order->currency ?? marvy_base_currency())?></td>
      </tr>
    </tbody>
    <tfoot>
      <tr><td colspan="3" class="text-right muted">Shipping</td><td class="text-right mono"><?=marvy_money($shipping, $order->currency ?? marvy_base_currency())?></td></tr>
      <tr><td colspan="3" class="text-right"><strong>Total charged</strong></td><td class="text-right mono"><strong><?=marvy_money($order->gross_amount, $order->currency ?? marvy_base_currency())?></strong></td></tr>
      <?php if (bccomp((string)($order->refunded_amount ?? '0'), '0', 8) > 0): ?>
      <tr><td colspan="3" class="text-right muted">Refunded to date</td><td class="text-right mono">−<?=marvy_money($order->refunded_amount, $order->currency ?? marvy_base_currency())?></td></tr>
      <?php endif; ?>
    </tfoot>
  </table>
  <p class="text-xs muted mb-0">This receipt reflects the order and payment status at the time of printing. Order history and status changes are recorded on the <a href="<?=site_url('dashboard/marketplace/orders/'.$order->public_id)?>">order page</a>.</p>
</div>
