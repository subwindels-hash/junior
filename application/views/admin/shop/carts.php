<?php defined('BASEPATH') OR exit('No direct script access allowed');
$csrf = function () {
    return '<input type="hidden" name="'.htmlspecialchars($this->security->get_csrf_token_name())
        .'" value="'.htmlspecialchars($this->security->get_csrf_hash()).'" readonly>';
};
$summary = $summary ?? array();
?>
<div class="row justify-between mb-4" style="align-items:flex-start;flex-wrap:wrap;gap:.75rem">
  <div>
    <h2 class="mb-0" style="font-size:1.4rem;font-weight:600">Carts</h2>
    <p class="muted text-sm mb-0">
      Baskets holding at least one line. Empty carts are not listed &mdash; a cart row is
      created the first time somebody opens the shop and is never deleted, so showing
      those would bury the real ones.
    </p>
  </div>
  <a class="btn btn-ghost btn-sm" href="<?=site_url('admin/shop')?>">&larr; Shop</a>
</div>

<div class="row mb-4" style="gap:.5rem;flex-wrap:wrap">
  <a class="btn btn-sm <?=$filter === 'all' ? 'btn-primary' : 'btn-ghost'?>"
     href="<?=site_url('admin/shop/carts')?>">
    All carts <span class="mono">(<?=number_format((int)($summary['all'] ?? $total))?>)</span>
  </a>
  <a class="btn btn-sm <?=$filter === 'blocked' ? 'btn-primary' : 'btn-ghost'?>"
     href="<?=site_url('admin/shop/carts?filter=blocked')?>">
    Needs attention <span class="mono">(<?=number_format((int)($summary['blocked'] ?? 0))?>)</span>
  </a>
</div>

<?php if ($filter === 'blocked'): ?>
  <p class="muted text-xs mb-3">
    These carts contain at least one line the customer cannot buy &mdash; the product was
    deleted, delisted, unpriced or is out of stock. A deleted product cannot be removed
    from the shop at all, which is why it needs staff.
  </p>
<?php endif; ?>

<?php if (empty($rows)): ?>
  <div class="card">
    <p class="muted text-sm mb-0">
      <?=$filter === 'blocked' ? 'No cart is stuck &mdash; every line can be bought.' : 'No cart is holding anything right now.'?>
    </p>
  </div>
<?php else: ?>
  <?php foreach ($rows as $row): $cart = $row['cart']; ?>
    <div class="card mb-4">
      <div class="row justify-between mb-3" style="align-items:flex-start;flex-wrap:wrap;gap:.5rem">
        <div>
          <h3 style="font-size:1rem;font-weight:600" class="mb-1">
            <a href="<?=site_url('admin/customers/'.$cart->user_public_id)?>">
              <?=htmlspecialchars((string)$cart->username)?>
            </a>
            <?php if ($row['blocked'] > 0): ?>
              <span class="badge badge-danger"><?=(int)$row['blocked']?> needs attention</span>
            <?php endif; ?>
          </h3>
          <p class="muted text-xs mb-0">
            <?=htmlspecialchars((string)$cart->email)?> &middot;
            <?=(int)$cart->line_count?> line<?=(int)$cart->line_count === 1 ? '' : 's'?> &middot;
            last changed <?=htmlspecialchars(date('M j, Y H:i', strtotime((string)$cart->last_touched)))?>
          </p>
        </div>
        <div class="row" style="gap:.4rem;align-items:center">
          <span class="mono text-sm"><?=marvy_money($row['subtotal'], $row['currency'])?></span>
          <form method="post" action="<?=site_url('admin/shop/carts/'.$cart->user_public_id.'/clear')?>"
                onsubmit="return confirm('Empty this customer\'s whole cart?');">
            <?=$csrf()?>
            <button class="btn btn-ghost btn-sm" type="submit">Clear cart</button>
          </form>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="table">
          <thead><tr><th>Product</th><th class="text-right">Unit price</th><th>Qty</th>
                     <th class="text-right">Line total</th><th>State</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($row['lines'] as $line): $item = $line['item']; ?>
            <tr>
              <td class="text-sm">
                <?php if (!empty($item->listing_public_id)): ?>
                  <a href="<?=site_url('shop/product/'.$item->listing_public_id)?>" target="_blank" rel="noopener">
                    <?=htmlspecialchars((string)($item->title ?? 'Listing removed'))?>
                  </a>
                <?php else: ?>
                  <span class="muted">(listing no longer exists)</span>
                <?php endif; ?>
              </td>
              <td class="text-right mono"><?=marvy_money($line['unit_price'], $row['currency'])?></td>
              <td class="mono"><?=(int)$item->quantity?></td>
              <td class="text-right mono"><?=marvy_money($line['line_total'], $row['currency'])?></td>
              <td class="text-xs">
                <?php if ($line['unavailable']): ?>
                  <span class="badge badge-danger">Not for sale</span>
                <?php elseif (!empty($line['price_error'])): ?>
                  <span class="badge badge-warning">No price</span>
                <?php elseif (!empty($line['out_of_stock'])): ?>
                  <span class="badge badge-warning">Stock</span>
                <?php else: ?>
                  <span class="badge badge-success badge-dot">Ready</span>
                <?php endif; ?>
              </td>
              <td class="text-right">
                <form method="post" action="<?=site_url('admin/shop/carts/'.$cart->user_public_id.'/remove')?>">
                  <?=$csrf()?>
                  <input type="hidden" name="item_id" value="<?=(int)$item->id?>">
                  <button class="btn btn-ghost btn-sm" type="submit">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if (!empty($cart->coupon_code)): ?>
        <p class="muted text-xs" style="margin:.75rem 0 0">
          Coupon <strong><?=htmlspecialchars((string)$cart->coupon_code)?></strong> is applied to this cart.
        </p>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <?php if ((int)$total > count($rows)): ?>
    <p class="muted text-xs">
      Showing <?=count($rows)?> of <?=number_format((int)$total)?> carts.
      <?php if ($page > 1): ?>
        <a href="<?=site_url('admin/shop/carts?page='.($page - 1).($filter === 'blocked' ? '&filter=blocked' : ''))?>">&larr; Previous</a>
      <?php endif; ?>
      <?php if (count($rows) === 25): ?>
        <a href="<?=site_url('admin/shop/carts?page='.($page + 1).($filter === 'blocked' ? '&filter=blocked' : ''))?>">Next &rarr;</a>
      <?php endif; ?>
    </p>
  <?php endif; ?>
<?php endif; ?>
