<?php defined('BASEPATH') OR exit('No direct script access allowed');
$csrf_name = $this->security->get_csrf_token_name(); $csrf_hash = $this->security->get_csrf_hash();
$total_pages = max(1, (int)ceil($total / $per_page));
$can_moderate_listings = in_array('*', $permissions ?? array(), true)
    || in_array('marketplace.moderate_listings', $permissions ?? array(), true);
?>
<div class="row justify-between mb-4" style="flex-wrap:wrap;gap:.75rem">
  <div>
    <h2 class="card-title mb-0">Marketplace operations</h2>
    <p class="muted text-sm">Curate, price and fulfil the platform storefront from here. <?=number_format($total)?> result(s)</p>
  </div>
  <div class="row" style="gap:.4rem;align-items:center;flex-wrap:wrap">
    <?php if ($can_manage): ?>
    <a class="btn btn-primary btn-sm" href="<?=site_url('admin/marketplace/listings/new')?>">+ New listing</a>
    <a class="btn btn-secondary btn-sm" href="<?=site_url('admin/marketplace/categories')?>">Categories</a>
    <?php endif; ?>
    <form method="get" action="<?=site_url('admin/marketplace')?>" class="row" style="gap:.4rem">
      <input type="hidden" name="tab" value="<?=htmlspecialchars($tab)?>">
      <input class="input" name="q" value="<?=htmlspecialchars((string)$filters['search'])?>" placeholder="Search PO, customer, email, product, reference">
      <input class="input" name="status" value="<?=htmlspecialchars((string)$filters['status'])?>" placeholder="<?=$tab === 'checkout-intents' ? 'Deposit status' : 'Order status'?>">
      <?php if ($tab === 'checkout-intents'): ?><select class="select" name="execution" aria-label="Order processing state"><option value="">Any order processing state</option><?php foreach (array('NOT_ATTEMPTED'=>'Not attempted','PROCESSING'=>'Processing','REVIEW'=>'Review','NOT_SUPPORTED'=>'Session only','COMPLETED'=>'Order created') as $state => $label): ?><option value="<?=$state?>" <?=($filters['execution'] ?? '') === $state ? 'selected' : ''?>><?=$label?></option><?php endforeach; ?></select><?php endif; ?>
      <?php if ($tab === 'orders'): ?><select class="select" name="payment">
        <option value="">Any payment</option>
        <?php foreach (array('PENDING','PAID','FAILED','REFUNDED','PARTIALLY_REFUNDED','UNKNOWN') as $pay_option): ?>
        <option value="<?=$pay_option?>" <?=((string)($filters['payment'] ?? '') === $pay_option) ? 'selected' : ''?>><?=$pay_option?></option>
        <?php endforeach; ?>
      </select>
      <select class="select" name="manual_status" aria-label="Manual classification"><option value="">Any manual classification</option><?php foreach (array('PROCESSING','ON_HOLD','COMPLETED','FAILED','CANCELED') as $manual): ?><option value="<?=$manual?>" <?=($filters['manual_status'] ?? '') === $manual ? 'selected' : ''?>><?=$manual?></option><?php endforeach; ?></select>
      <select class="select" name="product_type" aria-label="Product type"><option value="">Any product type</option>
        <?php foreach (array('DIGITAL', 'PHYSICAL') as $type): ?><option value="<?=$type?>" <?=($filters['product_type'] ?? '') === $type ? 'selected' : ''?>><?=$type?></option><?php endforeach; ?>
      </select>
      <label class="text-xs">From (UTC)<input class="input" type="date" name="date_from" value="<?=htmlspecialchars((string)($filters['date_from'] ?? ''))?>"></label>
      <label class="text-xs">To (UTC)<input class="input" type="date" name="date_to" value="<?=htmlspecialchars((string)($filters['date_to'] ?? ''))?>"></label>
      <?php endif; ?>
      <button class="btn btn-secondary btn-sm">Filter</button>
    </form>
  </div>
</div>
<div class="row mb-4" style="gap:.4rem"><?php foreach (array('orders'=>'Escrow orders','checkout-intents'=>'Checkout evidence','listings'=>'Listings','analytics'=>'Analytics') as $key=>$label): ?><a class="btn btn-sm <?=$tab === $key ? 'btn-primary' : 'btn-ghost'?>" href="<?=site_url('admin/marketplace?tab='.$key)?>"><?=$label?></a><?php endforeach; ?></div>
<?php if ($tab === 'analytics'): ?>
<?php $a = $analytics; ?>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem;margin-bottom:1rem">
  <div class="card"><h3 class="card-title">Gross merchandise value</h3><p style="font-size:1.6rem;font-weight:700"><?=marvy_money($a['gmv'])?></p><p class="text-xs muted">All marketplace orders, all statuses.</p></div>
  <div class="card"><h3 class="card-title">Released from escrow</h3><p style="font-size:1.6rem;font-weight:700"><?=marvy_money($a['released'])?></p><p class="text-xs muted">Completed orders only.</p></div>
</div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:1rem">
  <div class="card"><h3 class="card-title">Orders by status</h3><?php if (empty($a['by_status'])): ?><p class="muted">No orders yet.</p><?php else: ?><table class="table"><tbody><?php foreach ($a['by_status'] as $row): ?><tr><td><span class="badge badge-default"><?=htmlspecialchars($row->status)?></span></td><td class="text-right"><?=number_format((int)$row->n)?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div>
  <div class="card"><h3 class="card-title">Listings by status</h3><?php if (empty($a['listings'])): ?><p class="muted">No listings yet.</p><?php else: ?><table class="table"><tbody><?php foreach ($a['listings'] as $row): ?><tr><td><span class="badge badge-default"><?=htmlspecialchars($row->status)?></span></td><td class="text-right"><?=number_format((int)$row->n)?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div>
  <div class="card"><h3 class="card-title">Top 5 listings by orders</h3><?php if (empty($a['top_listings'])): ?><p class="muted">No sales yet.</p><?php else: ?><table class="table"><tbody><?php foreach ($a['top_listings'] as $row): ?><tr><td><?=htmlspecialchars($row->title)?></td><td class="text-right"><?=number_format((int)$row->n)?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div>
</div>
<?php else: ?>
<div class="card overflow-x-auto">
<?php if ($tab === 'listings' && empty($listing_deletion_ready) && $can_manage): ?><div class="alert alert-warning" role="alert">Listing deletion is unavailable until database upgrade 064 is applied. Existing listings remain available. Back up the database and follow the deployment upgrade instructions.</div><?php endif; ?>
<?php if ($tab === 'checkout-intents'): ?><p class="muted text-sm">These are recorded checkout attempts, not orders. A successful deposit may have credited the wallet without an order. Reconcile existing payments and orders before taking action; do not charge again.</p><?php endif; ?>
<?php if (empty($rows)): ?><p class="muted">No records match this filter.</p>
<?php elseif ($tab === 'checkout-intents'): ?><table class="table"><thead><tr><th>Checkout evidence</th><th>Customer</th><th>Quoted total</th><th>Deposit</th><th>Payment status</th><th>Order processing</th><th>Created (UTC)</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr>
<td><a class="mono text-xs" href="<?=site_url('admin/marketplace/checkout-intents/'.$row->public_id)?>"><?=htmlspecialchars((string)$row->public_id)?></a></td><td><?=htmlspecialchars((string)$row->buyer_username)?> (#<?=(int)$row->user_id?>)</td><td><?=marvy_money($row->total_base, $row->base_currency)?></td><td><?=htmlspecialchars((string)($row->payment_public_id ?? 'Not linked'))?></td><td><?=htmlspecialchars((string)($row->payment_status ?? 'No deposit recorded'))?></td><td><?=htmlspecialchars((string)(($row->execution_status ?? '') === 'COMPLETED' ? 'Order created' : ($row->execution_status ?? 'Not attempted')))?><?php if (!empty($row->linked_order_public_id)): ?><div class="text-xs"><a href="<?=site_url('admin/marketplace/orders/'.$row->linked_order_public_id)?>"><?=htmlspecialchars((string)($row->linked_order_po ?: $row->linked_order_public_id))?></a></div><?php endif; ?><?php if (!empty($row->execution_reason)): ?><div class="text-xs muted"><?=htmlspecialchars((string)$row->execution_reason)?></div><?php endif; ?></td><td><?=htmlspecialchars((string)$row->created_at)?></td></tr><?php endforeach; ?></tbody></table>
<?php elseif ($tab === 'orders'): ?><table class="table"><thead><tr><th>Purchase order</th><th>Listing</th><th>Buyer</th><th class="text-right">Gross</th><th>Payment</th><th>Workflow</th><th>Manual classification</th><th>Created</th></tr></thead><tbody><?php foreach ($rows as $row): $pay = \Marketplace_order_model::payment_status($row); ?><tr><td><a class="mono text-xs" href="<?=site_url('admin/marketplace/orders/'.$row->public_id)?>"><?=htmlspecialchars((string)($row->po_number ?: $row->public_id))?></a><div class="text-xs muted mono"><?=htmlspecialchars($row->public_id)?></div></td><td><?=htmlspecialchars((string)$row->listing_title)?><div class="text-xs muted"><?=htmlspecialchars((string)($row->product_type ?? ''))?></div></td><td><?=htmlspecialchars((string)$row->buyer_username)?> (#<?=(int)$row->buyer_id?>)<div class="text-xs muted"><?=htmlspecialchars((string)($row->buyer_email ?? ''))?></div></td><td class="text-right"><?=marvy_money($row->gross_amount, $row->currency ?? marvy_base_currency())?></td><td><span class="badge <?=$pay === 'PAID' ? 'badge-success' : (in_array($pay, array('UNPAID','FAILED'), true) ? 'badge-danger' : 'badge-default')?>"><?=htmlspecialchars($pay)?></span></td><td><span class="badge <?=$row->status === 'ON_HOLD' ? 'badge-warning' : 'badge-default'?>"><?=htmlspecialchars($row->status)?></span></td><td><?=htmlspecialchars((string)($row->manual_status ?: 'Not set'))?></td><td class="text-xs muted"><?=htmlspecialchars($row->created_at)?></td></tr><?php endforeach; ?></tbody></table>
<?php else: ?>
<?php if ($can_manage): ?>
<form method="post" action="<?=site_url('admin/marketplace/listings/bulk')?>" id="bulk-listings-form"
      data-confirm="Apply this action to every checked listing?" >
<input type="hidden" name="<?=$csrf_name?>" value="<?=$csrf_hash?>">
<div class="row mb-2" style="gap:.5rem;align-items:center;flex-wrap:wrap">
  <select class="select btn-sm" name="bulk_action" required>
    <option value="">Bulk action…</option>
    <option value="publish">Publish</option>
    <option value="unpublish">Unpublish</option>
    <option value="archive">Archive</option>
    <option value="feature">Feature</option>
    <option value="unfeature">Unfeature</option>
  </select>
  <button class="btn btn-secondary btn-sm" type="submit">Apply to selected</button>
  <span class="text-xs muted">Check listings below, choose an action, apply. Each listing is still validated and audited individually.</span>
</div>
</form>
<?php endif; ?>
<table class="table"><thead><tr>
  <?php if ($can_manage): ?><th style="width:1.5rem"><input type="checkbox" data-check-all=".listing-check" aria-label="Select every listing"></th><?php endif; ?>
  <th>Listing</th><th>Price</th><th>Stock</th><th>Type</th><th>Status</th><th>Actions</th>
</tr></thead><tbody><?php foreach ($rows as $row): ?><tr>
<?php if ($can_manage): ?><td><input class="listing-check" type="checkbox" name="listing_ids[]" value="<?=htmlspecialchars($row->public_id)?>" form="bulk-listings-form"></td><?php endif; ?>
<td><div class="row" style="gap:.5rem;align-items:center"><?php if (!empty($row->image)): ?><img alt="" src="<?=base_url($row->image)?>" style="width:2.5rem;height:2.5rem;object-fit:contain;background:var(--surface-muted,#f8fafc);border-radius:.4rem;display:block"><?php endif; ?><div><strong><?=htmlspecialchars($row->title)?></strong><?php if ((int)$row->is_featured === 1): ?> <span class="badge badge-warning">Featured</span><?php endif; ?><div class="mono text-xs muted"><?=htmlspecialchars($row->public_id)?></div><div class="text-xs muted"><?=htmlspecialchars($row->category)?></div></div></div></td><td><?=marvy_price($row->price, null, false, $row->currency ?? marvy_base_currency())?><?php if (($row->currency ?? marvy_base_currency()) !== marvy_base_currency()): ?><div class="text-xs muted">Stored as <?=htmlspecialchars(marvy_money($row->price, $row->currency))?></div><?php endif; ?><?php if ($row->promo_price !== null && (float)$row->promo_price > 0 && bccomp($row->promo_price, $row->price, 8) < 0): ?><div class="text-xs"><span class="badge badge-warning">Promo <?=marvy_price($row->promo_price, null, false, $row->currency ?? marvy_base_currency())?></span></div><?php endif; ?></td><td><?=$row->stock === null ? '∞' : (int)$row->stock?></td><td><span class="badge badge-default"><?=htmlspecialchars($row->product_type)?></span></td><td><span class="badge badge-default"><?=htmlspecialchars($row->status)?></span></td><td><?php if ($can_manage): ?><div class="row" style="gap:.3rem;flex-wrap:wrap"><a class="btn btn-secondary btn-sm" href="<?=site_url('admin/marketplace/listings/'.$row->public_id.'/edit')?>">Edit</a><form method="post" action="<?=site_url('admin/marketplace/listings/'.$row->public_id.'/status')?>"><input type="hidden" name="<?=$csrf_name?>" value="<?=$csrf_hash?>"><input type="hidden" name="status" value="<?=$row->status === 'ACTIVE' ? 'PAUSED' : 'ACTIVE'?>"><button class="btn btn-ghost btn-sm"><?=$row->status === 'ACTIVE' ? 'Unpublish' : 'Publish'?></button></form><form method="post" action="<?=site_url('admin/marketplace/listings/'.$row->public_id.'/status')?>" data-confirm="Archive this listing? It disappears from the storefront." ><input type="hidden" name="<?=$csrf_name?>" value="<?=$csrf_hash?>"><input type="hidden" name="status" value="ARCHIVED"><button class="btn btn-ghost btn-sm">Archive</button></form><?php if (!empty($listing_deletion_ready)): ?><form method="post" action="<?=site_url('admin/marketplace/listings/'.$row->public_id.'/delete')?>" data-confirm="Delete this listing? It will be removed from sale and listing management. Existing orders and deliveries will be kept."><input type="hidden" name="<?=$csrf_name?>" value="<?=$csrf_hash?>"><button class="btn btn-ghost btn-sm" type="submit">Delete</button></form><?php endif; ?><form method="post" action="<?=site_url('admin/marketplace/listings/'.$row->public_id.'/feature')?>"><input type="hidden" name="<?=$csrf_name?>" value="<?=$csrf_hash?>"><input type="hidden" name="featured" value="<?=(int)$row->is_featured === 1 ? '0' : '1'?>"><button class="btn btn-ghost btn-sm"><?=(int)$row->is_featured === 1 ? 'Unfeature' : 'Feature'?></button></form></div><?php endif; ?><?php if ($can_moderate_listings): ?><form method="post" action="<?=site_url('admin/marketplace/listings/'.$row->public_id.'/moderate')?>" class="row" style="gap:.3rem;flex-wrap:wrap;margin-top:.3rem"><input type="hidden" name="<?=$csrf_name?>" value="<?=$csrf_hash?>"><input class="input" name="note" value="<?=htmlspecialchars((string)$row->moderation_note)?>" placeholder="Moderation note"><select class="select" name="status"><option>ACTIVE</option><option>REJECTED</option><option>PAUSED</option><option>ARCHIVED</option></select><button class="btn btn-secondary btn-sm">Moderate</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table>
<?php endif; ?>
</div>
<?php if ($total_pages > 1): ?><div class="row justify-between mt-4"><?=$page > 1 ? '<a class="btn btn-ghost btn-sm" href="'.site_url('admin/marketplace?'.http_build_query(array('tab'=>$tab,'page'=>$page-1,'status'=>$filters['status'],'q'=>$filters['search'],'payment'=>$filters['payment'],'manual_status'=>$filters['manual_status'],'execution'=>$filters['execution'],'product_type'=>$filters['product_type'],'date_from'=>$filters['date_from'],'date_to'=>$filters['date_to']))).'">← Previous</a>' : '<span></span>'?><span class="muted text-sm">Page <?=$page?> of <?=$total_pages?></span><?=$page < $total_pages ? '<a class="btn btn-ghost btn-sm" href="'.site_url('admin/marketplace?'.http_build_query(array('tab'=>$tab,'page'=>$page+1,'status'=>$filters['status'],'q'=>$filters['search'],'payment'=>$filters['payment'],'manual_status'=>$filters['manual_status'],'execution'=>$filters['execution'],'product_type'=>$filters['product_type'],'date_from'=>$filters['date_from'],'date_to'=>$filters['date_to']))).'">Next →</a>' : '<span></span>'?></div><?php endif; ?>
<?php endif; ?>
