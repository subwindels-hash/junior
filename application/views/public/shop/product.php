<?php defined('BASEPATH') OR exit('No direct script access allowed');
$l = $listing;
$on_sale = $l->promo_price !== null && (float)$l->promo_price > 0 && bccomp($l->promo_price, $l->price, 8) < 0;
$effective_price = $on_sale ? $l->promo_price : $l->price;
?>
<section class="ws-section-sm">
  <div class="container" style="max-width:1100px">
    <a class="text-xs muted" href="<?=site_url('shop')?>">← Shop</a>
    <div style="display:grid;grid-template-columns:minmax(0,1.3fr) minmax(280px,1fr);gap:2rem;margin-top:1rem">
      <div>
        <div class="card">
          <?php
            $gallery = (!empty($listing_images) && is_array($listing_images)) ? $listing_images : array();
            if (empty($gallery) && !empty($l->image)) {
                $gallery = array((object)array('storage_key' => $l->image));
            }
          ?>
          <?php if (!empty($gallery)): ?>
            <div class="mb-4" data-product-gallery>
              <img data-gallery-main alt="<?=htmlspecialchars($l->title)?>" src="<?=base_url($gallery[0]->storage_key)?>" style="width:100%;max-height:22rem;object-fit:contain;background:var(--surface-muted,#f8fafc);border-radius:.75rem;display:block;padding:.75rem">
              <?php if (count($gallery) > 1): ?>
                <div class="row" style="gap:.5rem;flex-wrap:wrap;margin-top:.75rem">
                  <?php foreach ($gallery as $gi => $gimg): ?>
                    <button type="button" class="product-gallery-thumb <?=$gi === 0 ? 'is-active' : ''?>" data-gallery-thumb data-gallery-src="<?=htmlspecialchars(base_url($gimg->storage_key))?>" aria-label="View image <?=$gi + 1?>">
                      <img alt="" src="<?=base_url($gimg->storage_key)?>" style="width:4.25rem;height:4.25rem;object-fit:contain;display:block;padding:.2rem;border-radius:.35rem">
                    </button>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <div class="row" style="gap:.4rem">
            <span class="badge badge-default"><?=htmlspecialchars($l->category)?></span>
            <span class="badge badge-default"><?=$l->product_type === 'PHYSICAL' ? 'Physical product' : 'Digital product'?></span>
            <?php if ((int)$l->is_featured === 1): ?><span class="badge badge-warning">Featured</span><?php endif; ?>
            <?php if (!empty($rating['count'])): ?><span class="badge badge-info">★ <?=number_format($rating['average'],1)?> (<?=$rating['count']?>)</span><?php endif; ?>
          </div>
          <h1 class="mt-3" style="font-size:1.6rem"><?=htmlspecialchars($l->title)?></h1>
          <div class="mt-2 product-description" style="line-height:1.7"><?=marvy_product_description_html($l->description)?></div>
        </div>

        <div class="card mt-4">
          <h3 class="card-title">Delivery &amp; refund policy</h3>
          <?php if ($l->product_type === 'PHYSICAL'): ?>
            <p class="text-sm muted">Ships within <?=(int)$l->delivery_days?> day(s) once payment is confirmed. Provide a shipping address at checkout; you can track your order from My Orders.</p>
          <?php else: ?>
            <p class="text-sm muted">Delivered digitally within <?=(int)$l->delivery_days?> day(s) — most digital items unlock immediately after payment. Access appears under Dashboard → Downloads.</p>
          <?php endif; ?>
          <p class="text-sm muted">Your payment stays secured in escrow until you accept delivery or the review window closes. See our <a href="<?=site_url('refund-policy')?>">refund policy</a> for details.</p>
        </div>

        <?php if (!empty($reviews)): ?>
        <div class="card mt-4">
          <h3 class="card-title">Reviews</h3>
          <?php foreach ($reviews as $r): ?>
            <?php
              // Reviewers keep their own picture when they have uploaded one;
              // otherwise one of four bundled customer portraits is picked
              // from the username, so the same reviewer always looks the same
              // review after review. These are stock-style photographs of
              // people, not illustrations — a review with a cartoon face next
              // to it reads as fake, which is the opposite of what a review is
              // for. Nobody depicted is a real customer; the alt text says the
              // name so a screen reader announces the reviewer, not the photo.
              $__avatar = !empty($r->avatar_url)
                ? $r->avatar_url
                : base_url('assets/images/reviews/reviewer-'.((crc32((string)$r->username) % 4) + 1).'.jpg');
            ?>
            <div class="row mb-3" style="gap:.85rem;align-items:flex-start;border-bottom:1px solid var(--color-border);padding-bottom:.75rem">
              <img src="<?=htmlspecialchars($__avatar)?>" width="44" height="44" loading="lazy"
                   alt="<?=htmlspecialchars($r->username)?>"
                   style="width:44px;height:44px;border-radius:50%;object-fit:cover;flex:none">
              <div style="flex:1;min-width:0">
                <div class="row justify-between" style="gap:.5rem;flex-wrap:wrap">
                  <strong aria-label="<?=(int)$r->rating?> out of 5"><?=str_repeat('★', (int)$r->rating).str_repeat('☆', 5-(int)$r->rating)?></strong>
                  <span class="text-xs muted"><?=htmlspecialchars($r->username)?> · <?=htmlspecialchars(date('M j, Y', strtotime($r->created_at)))?></span>
                </div>
                <?php if ($r->title): ?><div class="font-medium mt-1"><?=htmlspecialchars($r->title)?></div><?php endif; ?>
                <?php if ($r->body): ?><p class="text-sm muted mt-1 mb-0"><?=htmlspecialchars($r->body)?></p><?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <aside class="card" style="height:max-content">
        <h3 class="card-title">Buy</h3>
        <p style="font-size:1.6rem;font-weight:700"><?=marvy_price($effective_price, null, true, $l->currency ?? marvy_base_currency())?>
          <?php if ($on_sale): ?><br><span class="text-sm muted" style="text-decoration:line-through;font-weight:400"><?=marvy_price($l->price, null, false, $l->currency ?? marvy_base_currency())?></span> <span class="badge badge-warning">Promo</span><?php endif; ?>
        </p>
        <p class="text-sm muted"><?=($l->stock === null ? 'In stock' : ((int)$l->stock > 0 ? number_format((int)$l->stock).' available' : 'Sold out'))?></p>

        <?php if ($l->stock !== null && (int)$l->stock < 1): ?>
          <div class="alert alert-warning">This item is sold out.</div>
        <?php elseif (!$current_user): ?>
        <form method="get" action="<?=site_url('checkout')?>" class="stack">
          <input type="hidden" name="listing" value="<?=htmlspecialchars($l->public_id)?>">
          <label class="label" for="quantity">Quantity</label>
          <input class="input mb-3" id="quantity" type="number" name="quantity" value="1" min="1"
                 max="<?=min(100, $l->stock === null ? 100 : (int)$l->stock)?>" required>
          <button class="btn btn-primary btn-block" type="submit">Proceed to checkout</button>
        </form>
        <p class="text-xs muted mt-3 mb-0">Sign in or create an account on the next step to complete payment.</p>
        <?php else: ?>
        <form method="post" action="<?=site_url('cart/add')?>" class="stack">
          <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
          <input type="hidden" name="listing" value="<?=htmlspecialchars($l->public_id)?>">
          <input type="hidden" name="redirect_to" value="cart">
          <label class="label" for="quantity">Quantity</label>
          <input class="input mb-3" id="quantity" type="number" name="quantity" value="1" min="1"
                 max="<?=min(100, $l->stock === null ? 100 : (int)$l->stock)?>" required>
          <button class="btn btn-primary btn-block" type="submit">Add to Cart</button>
        </form>
        <form method="post" action="<?=site_url('cart/add')?>" class="mt-2">
          <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
          <input type="hidden" name="listing" value="<?=htmlspecialchars($l->public_id)?>">
          <input type="hidden" name="quantity" value="1">
          <input type="hidden" name="redirect_to" value="checkout">
          <button class="btn btn-secondary btn-block" type="submit">Buy Now</button>
        </form>
        <?php endif; ?>
        <hr class="my-4">
        <p class="text-xs muted">The final price is always the server-side catalogue price. Payment is secured through your wallet until delivery is confirmed.</p>
      </aside>
    </div>
  </div>
</section>
<script src="<?=base_url('assets/js/product-gallery.js')?>" <?=csp_nonce_attr()?>></script>
<script <?=csp_nonce_attr()?>>
(function(){
  if(typeof fbq!=='function') return;
  fbq('track','ViewContent',<?=json_encode(array(
    'content_ids' => array((string)$l->public_id),
    'content_type' => 'product',
    'content_name' => (string)$l->title,
    'currency' => strtoupper((string)($l->currency ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'USD'))),
    'value' => round(($on_sale ? (float)$l->promo_price : (float)$l->price), 2),
  ), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE)?>);
})();
</script>
