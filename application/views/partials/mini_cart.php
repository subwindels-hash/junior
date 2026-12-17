<?php defined('BASEPATH') OR exit('No direct script access allowed');
// Read the same account cart and live prices as /cart; never create a cart
// merely because a customer visited a page. Do not expose another user's cart.
$mini_user = $current_user ?? null;
$mini_view = null;
$mini_error = false;
if ($mini_user && !empty($mini_user->id)) {
    try {
        $this->load->library('CartService');
        $mini_view = $this->cartservice->staff_view((int)$mini_user->id);
    } catch (Throwable $e) {
        $mini_error = true;
        log_message('error', 'Mini-cart could not be loaded.');
    }
}
$mini_count = 0;
foreach (($mini_view['lines'] ?? array()) as $mini_line) $mini_count += max(0, (int)$mini_line['item']->quantity);
?>
<details class="ws-mini-cart" data-mini-cart>
  <summary class="ws-mini-cart-toggle" aria-label="Shopping cart<?=$mini_user && !$mini_error ? ', '.$mini_count.' items' : ''?>">
    <span aria-hidden="true">🛒</span><span class="ws-mini-cart-label">Cart</span>
    <?php if ($mini_user && !$mini_error): ?><span class="ws-mini-cart-count" data-cart-count><?=$mini_count?></span><?php endif; ?>
  </summary>
  <div class="ws-mini-cart-panel" aria-label="Shopping cart contents">
    <h2 class="ws-mini-cart-heading">Your cart</h2>
    <?php if (!$mini_user): ?>
      <p class="text-sm muted">Sign in to view your cart.</p>
      <a class="btn btn-primary btn-sm" href="<?=site_url('login')?>">Sign in</a>
      <a class="btn btn-ghost btn-sm" href="<?=site_url('shop')?>">Continue shopping</a>
    <?php elseif ($mini_error): ?>
      <p class="text-sm">Your cart is temporarily unavailable. Please try again.</p>
      <a class="btn btn-secondary btn-sm" href="<?=site_url('cart')?>">View cart</a>
    <?php elseif (empty($mini_view['lines'])): ?>
      <p class="text-sm muted">Your cart is empty.</p>
      <a class="btn btn-primary btn-sm" href="<?=site_url('shop')?>">Continue shopping</a>
    <?php else: ?>
      <div class="ws-mini-cart-items">
      <?php foreach ($mini_view['lines'] as $mini_line): $mini_item = $mini_line['item']; ?>
        <div class="ws-mini-cart-item">
          <?php if (!empty($mini_item->image)): ?><img src="<?=htmlspecialchars(base_url($mini_item->image), ENT_QUOTES, 'UTF-8')?>" alt="" loading="lazy"><?php endif; ?>
          <div class="ws-mini-cart-info">
            <a href="<?=site_url('shop/product/'.rawurlencode((string)$mini_item->listing_public_id))?>"><?=htmlspecialchars((string)$mini_item->title, ENT_QUOTES, 'UTF-8')?></a>
            <?php if (!empty($mini_line['unavailable']) || !empty($mini_line['price_error'])): ?>
              <div class="text-xs">Unavailable — review your cart</div>
            <?php else: ?>
              <div class="text-xs muted"><?=marvy_money($mini_line['unit_price'], $mini_view['currency'])?> × <?=(int)$mini_item->quantity?></div>
              <strong class="text-sm"><?=marvy_money($mini_line['line_total'], $mini_view['currency'])?></strong>
            <?php endif; ?>
            <form method="post" action="<?=site_url('cart/remove')?>">
              <input type="hidden" name="<?=htmlspecialchars($this->security->get_csrf_token_name(), ENT_QUOTES, 'UTF-8')?>" value="<?=htmlspecialchars($this->security->get_csrf_hash(), ENT_QUOTES, 'UTF-8')?>">
              <input type="hidden" name="listing" value="<?=htmlspecialchars((string)$mini_item->listing_public_id, ENT_QUOTES, 'UTF-8')?>">
              <button type="submit" class="btn btn-ghost btn-sm" aria-label="Remove <?=htmlspecialchars((string)$mini_item->title, ENT_QUOTES, 'UTF-8')?>">Remove</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
      </div>
      <p class="ws-mini-cart-total"><span>Subtotal</span><strong><?=marvy_money($mini_view['subtotal'], $mini_view['currency'])?></strong></p>
      <div class="ws-mini-cart-actions"><a class="btn btn-secondary btn-sm" href="<?=site_url('cart')?>">View Cart</a><a class="btn btn-primary btn-sm" href="<?=site_url('checkout')?>">Checkout</a></div>
    <?php endif; ?>
  </div>
</details>
