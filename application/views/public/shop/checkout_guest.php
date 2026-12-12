<?php defined('BASEPATH') OR exit('No direct script access allowed');
$csrf_name = $this->security->get_csrf_token_name();
$csrf_hash = $this->security->get_csrf_hash();
$csrf = '<input type="hidden" name="'.htmlspecialchars($csrf_name).'" value="'.htmlspecialchars($csrf_hash).'">';
$on_sale = $listing->promo_price !== null && (float)$listing->promo_price > 0 && bccomp($listing->promo_price, $listing->price, 8) < 0;
?>
<section class="ws-section-sm">
  <div class="container" style="max-width:1000px">
    <h1>Checkout</h1>
    <p class="muted text-sm">Sign in or create an account to complete your purchase.</p>
    <?php $this->load->view('partials/flash'); ?>

    <div style="display:grid;grid-template-columns:minmax(0,1.4fr) minmax(280px,1fr);gap:1.5rem;align-items:start">

      <div class="stack">

        <div class="card">
          <h3 class="card-title">Already have an account? Sign in</h3>
          <form method="post" action="<?=site_url('login')?>" class="stack" autocomplete="on">
            <?=$csrf?>
            <label class="field mb-0"><span class="label">Email, username or user ID</span>
              <input class="input" name="identifier" type="text" autocomplete="username" required></label>
            <label class="field mb-0"><span class="label">Password</span>
              <input class="input" name="password" type="password" autocomplete="current-password" required></label>
            <div class="row justify-between" style="align-items:center;gap:.75rem;flex-wrap:wrap">
              <label class="row" style="gap:.5rem;align-items:center;margin:0">
                <input type="checkbox" name="remember" value="1"><span class="text-sm">Remember me</span>
              </label>
              <a class="text-sm" href="<?=site_url('forgot-password')?>">Forgot password?</a>
            </div>
            <button class="btn btn-primary" type="submit">Sign in &amp; continue to payment</button>
          </form>
        </div>

        <div class="card">
          <h3 class="card-title">New here? Create an account</h3>
          <p class="text-xs muted mb-3">Create a free account to proceed to payment. Your cart/checkout will be ready after signup.</p>
          <form method="post" action="<?=site_url('register')?>" class="stack" autocomplete="on">
            <?=$csrf?>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="field mb-0"><span class="label">First name</span>
                <input class="input" name="first_name" type="text" autocomplete="given-name" maxlength="100"></label>
              <label class="field mb-0"><span class="label">Last name</span>
                <input class="input" name="last_name" type="text" autocomplete="family-name" maxlength="100"></label>
            </div>
            <label class="field mb-0"><span class="label">Username</span>
              <input class="input" name="username" type="text" autocomplete="username" required minlength="3" maxlength="64" pattern="[A-Za-z0-9]+"></label>
            <label class="field mb-0"><span class="label">Email</span>
              <input class="input" name="email" type="email" autocomplete="email" required maxlength="255"></label>
            <label class="field mb-0"><span class="label">Password</span>
              <input class="input" name="password" type="password" autocomplete="new-password" required minlength="8">
              <span class="hint">At least 8 characters.</span></label>
            <label class="field mb-0"><span class="label">Confirm password</span>
              <input class="input" name="password_confirm" type="password" autocomplete="new-password" required minlength="8"></label>
            <label class="row" style="gap:.5rem;align-items:flex-start">
              <input type="checkbox" name="terms" value="1" required style="margin-top:.2rem">
              <span class="text-sm">I agree to the <a href="<?=site_url('terms')?>" target="_blank" rel="noopener">Terms of Service</a> and <a href="<?=site_url('privacy')?>" target="_blank" rel="noopener">Privacy Policy</a>.</span>
            </label>
            <button class="btn btn-primary" type="submit">Create account &amp; continue to payment</button>
          </form>
        </div>

      </div>

      <aside class="card" style="height:max-content">
        <h3 class="card-title">Order summary</h3>
        <div class="row mb-3" style="gap:.75rem;align-items:flex-start">
          <?php if (!empty($listing->image)): ?>
            <img alt="" src="<?=base_url($listing->image)?>" style="width:4.5rem;height:4.5rem;object-fit:contain;background:var(--surface-muted,#f8fafc);border-radius:.5rem;display:block;padding:.25rem;flex:none">
          <?php endif; ?>
          <div style="min-width:0">
            <div class="font-medium"><?=htmlspecialchars($listing->title)?></div>
            <div class="text-xs muted"><?=htmlspecialchars($listing->category)?> · <?=$listing->product_type === 'PHYSICAL' ? 'Physical' : 'Digital'?></div>
          </div>
        </div>

        <div class="row justify-between mb-1"><span class="text-sm muted">Price</span><span><?=marvy_price($unit_price, null, false, $listing->currency ?? marvy_base_currency())?><?php if ($on_sale): ?> <span class="text-xs muted" style="text-decoration:line-through"><?=marvy_price($listing->price, null, false, $listing->currency ?? marvy_base_currency())?></span><?php endif; ?></span></div>
        <div class="row justify-between mb-1"><span class="text-sm muted">Quantity</span><span><?=(int)$quantity?></span></div>
        <hr class="my-3">
        <div class="row justify-between" style="font-size:1.1rem;font-weight:700"><span>Total</span><span><?=marvy_price($total, null, false, $listing->currency ?? marvy_base_currency())?></span></div>
        <p class="text-xs muted mt-3 mb-0">After signing in or creating an account, you’ll be taken to payment to complete this order.</p>
        <a class="btn btn-ghost btn-block mt-3" href="<?=site_url('shop/product/'.$listing->public_id)?>">Back to product</a>
      </aside>

    </div>
  </div>
</section>
