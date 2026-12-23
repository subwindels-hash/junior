<?php defined('BASEPATH') OR exit('No direct script access allowed');
$csrf = '<input type="hidden" name="'.htmlspecialchars($this->security->get_csrf_token_name()).'" value="'.htmlspecialchars($this->security->get_csrf_hash()).'">';
$u = $current_user;
$has_price_error = false;
foreach (($lines ?? array()) as $line) { if (!empty($line['price_error'])) { $has_price_error = true; break; } }
?>
<section class="ws-section-sm">
  <div class="container" style="max-width:1000px">
    <h1>Checkout</h1>
    <?php $this->load->view('partials/flash'); ?>

    <?php if ($has_physical && !empty($shipping_methods)): ?>
    <div class="card mb-4">
      <h3 class="card-title">Choose shipping</h3>
      <p class="text-sm muted">Select a flat-rate method and update the total before entering your address. Changing the method reloads checkout.</p>
      <form method="get" action="<?=site_url('checkout')?>">
        <label class="field"><span class="label">Shipping option</span>
          <select class="input" name="shipping_method">
            <?php foreach ($shipping_methods as $m): ?>
            <option value="<?=htmlspecialchars($m->public_id)?>" <?=($shipping_method && $shipping_method->public_id === $m->public_id) ? 'selected' : ''?>><?=htmlspecialchars($m->name)?> — <?=htmlspecialchars(marvy_money($m->price, $m->currency))?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="btn btn-secondary btn-sm" type="submit">Update shipping and total</button>
      </form>
    </div>
    <?php endif; ?>

    <form method="post" action="<?=site_url('checkout/place')?>">
      <?=$csrf?>
      <input type="hidden" name="idempotency_key" value="<?=htmlspecialchars((string)$checkout_token)?>">
      <input type="hidden" name="displayed_quote_fingerprint" value="<?=htmlspecialchars((string)$displayed_quote_fingerprint)?>">
      <?php if ($shipping_method): ?><input type="hidden" name="shipping_method" value="<?=htmlspecialchars($shipping_method->public_id)?>"><?php endif; ?>
      <div style="display:grid;grid-template-columns:minmax(0,1.4fr) minmax(280px,1fr);gap:1.5rem">
        <div class="stack">
          <div class="card">
            <h3 class="card-title">Customer information</h3>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="field mb-0"><span class="label">Name</span>
                <input class="input" type="text" value="<?=htmlspecialchars($u->username)?>" disabled></label>
              <label class="field mb-0"><span class="label">Email</span>
                <input class="input" type="email" value="<?=htmlspecialchars($u->email)?>" disabled></label>
            </div>
          </div>

          <?php if ($has_physical): ?>
          <div class="card">
            <h3 class="card-title">Shipping information</h3><p class="text-sm"><a href="<?=site_url('dashboard/addresses')?>">Manage saved addresses</a></p><p class="text-sm muted">Review the recipient, phone and complete delivery address before placing your order.</p>
            <?php if (!empty($addresses)): ?>
              <label class="field"><span class="label">Use a saved address</span>
                <select class="select" name="shipping_address_id" id="ws-addr-select">
                  <option value="">Enter a new address below</option>
                  <?php foreach ($addresses as $a): ?>
                    <option value="<?=htmlspecialchars($a->public_id)?>" <?=(!empty($selected_address) ? $selected_address === (string)$a->public_id : !empty($a->is_default)) ? 'selected' : ''?>><?=htmlspecialchars($a->full_name)?> · <?=htmlspecialchars($a->phone)?> — <?=htmlspecialchars($a->line1)?><?=!empty($a->line2) ? ', '.htmlspecialchars($a->line2) : ''?>, <?=htmlspecialchars($a->city)?>, <?=htmlspecialchars((string)$a->state)?> <?=htmlspecialchars((string)$a->postal_code)?>, <?=htmlspecialchars($a->country_code)?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            <?php endif; ?>
            <div id="ws-new-address" class="grid gap-3 sm:grid-cols-2">
              <label class="field mb-0"><span class="label">Full name</span><input class="input" name="full_name" maxlength="160"></label>
              <label class="field mb-0"><span class="label">Recipient phone</span><input class="input" type="tel" name="phone" maxlength="32"></label>
              <label class="field mb-0" style="grid-column:1/-1"><span class="label">Street address and house number</span><input class="input" name="line1" maxlength="255"></label>
              <label class="field mb-0" style="grid-column:1/-1"><span class="label">Building details (optional)</span><input class="input" name="line2" maxlength="255"></label>
              <label class="field mb-0"><span class="label">City</span><input class="input" name="city" maxlength="120"></label>
              <label class="field mb-0"><span class="label">State/region</span><input class="input" name="state" maxlength="120"></label>
              <label class="field mb-0"><span class="label">Postal code</span><input class="input" name="postal_code" maxlength="32"></label>
              <label class="field mb-0"><span class="label">Country code (e.g. NG, US)</span><input class="input" name="country_code" maxlength="2" style="text-transform:uppercase"></label>
            </div>
            <label class="row mt-2" style="gap:.5rem;align-items:center">
              <input type="checkbox" name="save_address" value="1"><span class="text-sm">Save this address for next time</span>
            </label>
            <button class="btn btn-secondary btn-sm mt-2" type="submit" formaction="<?=site_url('checkout/save-address')?>" formnovalidate>Save this address now</button>
            <p class="text-xs muted">You can also enter an address for this order without saving it to your account.</p>
            <label class="field mt-3"><span class="label">Delivery instructions (optional, for this order only)</span><textarea class="input" name="delivery_instructions" maxlength="1000" rows="3"><?=htmlspecialchars((string)($delivery_instructions ?? ''))?></textarea></label>
          </div>

          <?php if (!empty($shipping_unavailable)): ?>
          <div class="alert alert-warning" role="alert"><strong>Shipping is not available yet.</strong> You can save your delivery address now, but an administrator must configure a shipping method before this order can be placed. No payment will be started.</div>
          <?php endif; ?>
          <?php if ($shipping_method): ?>
          <p class="text-sm muted">Selected shipping: <?=htmlspecialchars($shipping_method->name)?> — <?=marvy_money($shipping_method->price, $shipping_method->currency)?>. One fee applies per checkout.</p>
          <?php endif; ?>
          <?php endif; ?>

          <div class="card">
            <h3 class="card-title">Payment</h3>
            <?php
              $ci = &get_instance(); // $this in a view cannot see a library loaded here
              $ci->load->library('LedgerService');
              $has_funds = $ci->ledgerservice->covers($wallet, $total);
              $w_cur = $wallet->currency ?? marvy_base_currency();
              $methods = isset($payment_methods) && is_array($payment_methods) ? $payment_methods : array();
              $pay_cur = isset($pay_currency) ? $pay_currency : marvy_pay_currency();
              $fx = (float)(isset($fx_rate) ? $fx_rate : marvy_display_rate($pay_cur));
              if ($fx <= 0) $fx = 1.0;
              $pay_total = bcmul((string)$total, number_format($fx, 8, '.', ''), 8);
              // A customer with no wallet balance should land on the card
              // option, not on a manual transfer they have to wait for.
              $card_codes = array('paystack', 'flutterwave', 'razorpay', 'stripe');
              $default_gateway = null;
              if (!$has_funds && !empty($methods)) {
                $default_gateway = (string)$methods[0]->code;
                foreach ($methods as $m) {
                  if (in_array(strtolower((string)$m->code), $card_codes, true)) {
                    $default_gateway = (string)$m->code;
                    break;
                  }
                }
              }
            ?>
            <p class="text-sm muted" style="margin-top:-.35rem">
              <?php if (empty($methods)): ?>
                Pay from your wallet balance.
              <?php else: ?>
                Pay from your wallet balance, or straight away by card, bank transfer or ATM — <strong>no wallet top-up needed</strong>.
              <?php endif; ?>
            </p>
            <div class="stack" style="gap:.65rem">
              <label style="display:flex;gap:.75rem;align-items:flex-start;padding:.8rem 1rem;border:1px solid var(--slate-200,#e2e8f0);border-radius:.75rem;cursor:pointer">
                <input type="radio" name="payment_channel" value="wallet" <?= $has_funds ? 'checked' : 'disabled' ?> style="margin-top:.2rem">
                <div style="min-width:0">
                  <?php // The standard wallet block — identical to the Dashboard. ?>
                  <?php $this->load->view('partials/wallet_balance', array(
                      'wallet' => $wallet, 'size' => 'sm', 'label' => 'Wallet balance', 'badge' => true, 'hint' => true,
                  )); ?>
                  <?php if (!$has_funds): ?>
                    <div class="text-xs" style="color:#b45309;margin-top:.25rem">Not enough balance for this order.</div>
                  <?php endif; ?>
                </div>
              </label>

              <?php if (!empty($methods)): ?>
                <div class="text-xs muted" style="margin-top:.15rem"><?= $has_funds ? 'Or pay now by card / bank transfer / ATM:' : 'No wallet balance needed — pay now by card / bank transfer / ATM:' ?></div>
                <?php foreach ($methods as $m): ?>
                  <label style="display:flex;gap:.75rem;align-items:flex-start;padding:.8rem 1rem;border:1px solid var(--slate-200,#e2e8f0);border-radius:.75rem;cursor:pointer">
                    <input type="radio" name="payment_channel" value="<?=htmlspecialchars($m->code)?>" <?= ($default_gateway === $m->code) ? 'checked' : '' ?> style="margin-top:.2rem">
                    <div style="min-width:0">
                      <div class="font-medium"><?=htmlspecialchars($m->name)?><?php if (!$has_funds): ?> <span class="badge badge-success" style="font-size:.65rem;vertical-align:middle">No wallet needed</span><?php endif; ?></div>
                    <?php
                      $m_pct = (float)($m->fee_percent ?? 0);
                      $m_fixed = (float)($m->fee_fixed ?? 0);
                      $m_denom = 1 - ($m_pct / 100);
                      if ($m_denom <= 0) $m_denom = 1;
                      $m_needed_base = bcdiv(bcadd((string)$total, (string)$m_fixed, 8), (string)$m_denom, 8);
                      if ($m_pct > 0 || $m_fixed > 0) { $m_needed_base = bcadd($m_needed_base, '0.01000000', 8); }
                      $m_pay = bcmul($m_needed_base, number_format($fx, 8, '.', ''), 8);
                    ?>
                    <div class="text-sm muted">
                      Pay <?=marvy_money($m_pay, $pay_cur)?> securely now
                      <?php if ($m_pct > 0 || $m_fixed > 0): ?>
                        <span class="text-xs">(includes payment processing fee)</span>
                      <?php endif; ?>
                    </div>
                    </div>
                  </label>
                <?php endforeach; ?>
                <p class="text-xs muted mb-0">You'll be redirected to the secure payment page. Once confirmed, your order is placed automatically — you do not need to add funds first.</p>
              <?php endif; ?>

              <?php if (!$has_funds && empty($methods)): ?>
                <div class="alert alert-warning mb-0">Your wallet balance is too low for this order. <a href="<?=site_url('dashboard/add-funds')?>">Add funds</a> first.</div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <aside class="card" style="height:max-content">
          <h3 class="card-title">Order summary</h3>
          <?php foreach ($lines as $line): $item = $line['item']; ?>
            <div class="row justify-between text-sm mb-1"><span><?=htmlspecialchars($item->title)?> × <?=(int)$item->quantity?><?php if (!empty($line['price_error'])): ?><br><span class="text-xs" style="color:var(--danger-600)">Price unavailable</span><?php endif; ?></span><span class="mono"><?=marvy_money($line['line_total'], $currency)?></span></div>
          <?php endforeach; ?>
          <hr class="my-3">
          <div class="row justify-between"><span class="muted">Subtotal</span><span class="mono"><?=marvy_money($subtotal, $currency)?></span></div>
          <?php if (bccomp($discount, '0', 8) > 0): ?>
          <div class="row justify-between"><span class="muted">Discount</span><span class="mono">−<?=marvy_money($discount, $currency)?></span></div>
          <?php endif; ?>
          <?php if (!empty($shipping_unavailable)): ?><div class="row justify-between"><span class="muted">Shipping</span><span>Unavailable</span></div>
          <?php elseif (bccomp($shipping_cost ?? '0', '0', 8) > 0): ?>
          <div class="row justify-between"><span class="muted">Shipping</span><span class="mono"><?=marvy_money($shipping_cost, $currency)?></span></div>
          <?php endif; ?>
          <div class="row justify-between mt-2" style="border-top:1px dashed var(--slate-200);padding-top:.5rem">
            <strong><?=!empty($shipping_unavailable) ? 'Items total (shipping unavailable)' : 'Total'?></strong><strong class="mono" style="font-size:1.2rem"><?=marvy_money($total, $currency)?></strong>
          </div>
          <?php /* The charge is the base-currency total above; this line only tells the
                   customer what that is worth in the currency they were browsing in. */ ?>
          <?php if (strtoupper((string)$currency) === marvy_base_currency() && marvy_display_currency() !== marvy_base_currency()): ?>
            <div class="row justify-between">
              <span class="hint">Estimate in <?=htmlspecialchars(marvy_display_currency())?></span>
              <span class="hint mono">≈ <?=htmlspecialchars(marvy_display_money($total))?></span>
            </div>
          <?php endif; ?>
          <?php if ($has_price_error): ?><div class="alert alert-warning mt-3">One item cannot be converted to <?=htmlspecialchars($currency)?> yet. Please contact support.</div><?php endif; ?>
          <?php $can_pay = ($has_funds || !empty($methods)) && !$has_price_error && empty($shipping_unavailable); ?>
          <button class="btn btn-primary btn-block mt-3" type="submit" id="ws-place-order"
                  <?= $can_pay ? '' : 'disabled' ?>><?= ($has_funds ? 'Place order' : 'Continue to payment') ?></button>
          <a class="btn btn-ghost btn-block mt-2" href="<?=site_url('cart')?>">← Back to cart</a>
        </aside>
      </div>
    </form>
  </div>
</section>
<script <?=csp_nonce_attr()?>>
(function () {
  var radios = document.querySelectorAll('input[name="payment_channel"]');
  var btn = document.getElementById('ws-place-order');
  if (!radios.length || !btn) return;
  function sync() {
    var val = '';
    for (var i = 0; i < radios.length; i++) { if (radios[i].checked) { val = radios[i].value; break; } }
    btn.textContent = (val && val !== 'wallet') ? 'Continue to payment' : 'Place order';
  }
  for (var j = 0; j < radios.length; j++) { radios[j].addEventListener('change', sync); }
  sync();
})();
</script>
