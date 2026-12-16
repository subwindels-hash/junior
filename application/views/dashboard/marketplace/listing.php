<?php defined('BASEPATH') OR exit('No direct script access allowed');
$on_sale = $listing->promo_price !== null && (float)$listing->promo_price > 0 && bccomp($listing->promo_price, $listing->price, 8) < 0;
$effective_price = $on_sale ? $listing->promo_price : $listing->price;
?>
<div class="row mb-4" style="gap:.5rem"><a class="btn btn-ghost btn-sm" href="<?=site_url('dashboard/marketplace')?>">← Marketplace</a></div>
<div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:1rem">
  <div class="card">
    <?php
      $gallery = (!empty($listing_images) && is_array($listing_images)) ? $listing_images : array();
      if (empty($gallery) && !empty($listing->image)) {
          $gallery = array((object)array('storage_key' => $listing->image));
      }
    ?>
    <?php if (!empty($gallery)): ?>
      <div class="mb-4" data-product-gallery>
        <img data-gallery-main alt="<?=htmlspecialchars($listing->title)?>" src="<?=base_url($gallery[0]->storage_key)?>" style="width:100%;max-height:18rem;object-fit:contain;background:var(--surface-muted,#f8fafc);border-radius:.5rem;display:block;padding:.75rem">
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
    <span class="badge badge-default"><?=htmlspecialchars($listing->category)?></span>
    <span class="badge badge-default"><?=$listing->product_type === 'PHYSICAL' ? 'Physical product' : 'Digital product'?></span>
    <?php if ((int)$listing->is_featured === 1): ?><span class="badge badge-warning">Featured</span><?php endif; ?>
    <h2 class="mt-3" style="font-size:1.5rem;font-weight:650"><?=htmlspecialchars($listing->title)?></h2>
    <p class="text-sm muted">An official platform listing.</p>
    <div class="product-description" style="line-height:1.7"><?=marvy_product_description_html($listing->description)?></div>
  </div>
  <aside class="card" style="height:max-content">
    <h3 class="card-title">Order</h3>
    <div style="font-size:1.5rem;font-weight:700" class="mb-2">
      <?=marvy_price($effective_price, 'each', true, $listing->currency ?? marvy_base_currency())?>
      <?php if ($on_sale): ?><div class="text-sm muted" style="text-decoration:line-through;font-weight:400"><?=marvy_price($listing->price, null, false, $listing->currency ?? marvy_base_currency())?> <span class="badge badge-warning">Promo</span></div><?php endif; ?>
    </div>
    <p class="text-sm muted"><?=($listing->product_type === 'PHYSICAL' ? 'Ships' : 'Digital delivery')?> within <?=(int)$listing->delivery_days?> day(s). <?=($listing->stock === null ? 'Unlimited availability.' : number_format((int)$listing->stock).' currently available.')?></p>
    <?php // The standard wallet block — identical to the Dashboard. ?>
    <?php $this->load->view('partials/wallet_balance', array(
        'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
    )); ?>
    <?php if ($listing->stock !== null && (int)$listing->stock < 1): ?>
      <div class="alert alert-warning">This listing is sold out.</div>
    <?php else: ?>
    <form method="post" action="<?=site_url('cart/add')?>" class="stack">
      <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
      <input type="hidden" name="listing" value="<?=htmlspecialchars($listing->public_id)?>">
      <input type="hidden" name="redirect_to" value="cart">
      <label class="label" for="quantity">Quantity</label>
      <input class="input mb-4" id="quantity" type="number" name="quantity" value="1" min="1" max="<?=min(100, $listing->stock === null ? 100 : (int)$listing->stock)?>" required>
      <button class="btn btn-primary btn-block" type="submit">Add to Cart</button>
    </form>
    <form method="post" action="<?=site_url('cart/add')?>" class="mt-2">
      <input type="hidden" name="<?=$this->security->get_csrf_token_name()?>" value="<?=$this->security->get_csrf_hash()?>">
      <input type="hidden" name="listing" value="<?=htmlspecialchars($listing->public_id)?>">
      <input type="hidden" name="quantity" value="1">
      <input type="hidden" name="redirect_to" value="checkout">
      <button class="btn btn-secondary btn-block" type="submit">Buy Now</button>
    </form>
    <?php endif; ?>
    <hr class="my-4">
    <p class="text-xs muted">The final price is always the server-side catalogue price. Your payment remains secured until you accept delivery or the escrow window closes.</p>
  </aside>
</div>
<script src="<?=base_url('assets/js/product-gallery.js')?>" <?=csp_nonce_attr()?>></script>
